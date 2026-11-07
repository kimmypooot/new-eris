<?php

namespace Tests\Feature;

use App\Enums\UploadStatus;
use App\Enums\UserRole;
use App\Models\HgeDraft;
use App\Models\HgeGraduate;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeRecycleItem;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\SpreadsheetReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HgeRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
    }

    private function user(): User
    {
        return User::factory()->create(['role' => UserRole::User]);
    }

    public function test_a_user_sees_every_upload_with_the_unfinished_first(): void
    {
        $done = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Reviewed, 'original_filename' => 'done.pdf', 'created_at' => now()->subDay()]);
        $waiting = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Pending, 'original_filename' => 'waiting.pdf', 'created_at' => now()->subDays(5)]);
        $draft = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Draft, 'original_filename' => 'draft.pdf', 'created_at' => now()->subDays(2)]);

        $this->actingAs($this->user())->get('/hge/school-records')
            ->assertInertia(fn ($page) => $page
                ->component('Hge/Records/Index')
                ->where('uploads.total', 3)
                ->where('uploads.data.0.id', $waiting->id)
                ->where('uploads.data.1.id', $draft->id)
                ->where('uploads.data.2.id', $done->id)
                ->where('summary', ['completed' => 1, 'pending' => 2])
                ->where('isAdmin', false));
    }

    public function test_it_filters_by_school_and_year_and_by_column_values(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => 'ORMOC']);
        $kept = HgeUpload::factory()->create(['school_id' => $school->id, 'school_year' => '2025', 'extraction_status' => UploadStatus::Reviewed]);
        HgeUpload::factory()->create(['school_id' => $school->id, 'school_year' => '2024']);
        HgeUpload::factory()->create(['school_year' => '2025']);
        $status = urlencode(json_encode(['status' => ['reviewed']]));

        $this->actingAs($this->user())->get("/hge/school-records?school_id={$school->id}&school_year=2025")
            ->assertInertia(fn ($page) => $page->where('uploads.total', 1)->where('uploads.data.0.id', $kept->id)->where('uploads.data.0.school', 'SAMPLE UNIVERSITY-ORMOC'));
        $this->actingAs($this->user())->get("/hge/school-records?cf={$status}")->assertInertia(fn ($page) => $page->where('uploads.total', 3));

        $values = $this->actingAs($this->user())->getJson('/hge/school-records/column-values?column=year&school_id='.$school->id)->assertOk()->json();
        $this->assertSame(['2024', '2025'], array_column($values['values'], 'value'));
        $this->actingAs($this->user())->getJson('/hge/school-records/column-values?column=password')->assertNotFound();
    }

    public function test_a_user_may_look_but_only_an_admin_gets_the_actions(): void
    {
        $upload = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Reviewed, 'records_extracted' => 3]);

        $this->actingAs($this->user())->get("/hge/uploads/{$upload->id}")
            ->assertInertia(fn ($page) => $page->component('Hge/Records/Show')->where('isAdmin', false)->where('canRemove', false)->where('canReextract', false));
        $this->actingAs(User::factory()->admin()->create())->get("/hge/uploads/{$upload->id}")
            ->assertInertia(fn ($page) => $page->where('isAdmin', true)->where('canReextract', true)->where('canRemove', false));
    }

    public function test_the_detail_page_counts_saved_applied_and_staged_records(): void
    {
        $upload = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Draft]);
        HgeGraduate::factory()->count(2)->create(['upload_id' => $upload->id, 'school_id' => $upload->school_id]);
        \App\Models\HgeApplication::factory()->create(['graduate_id' => HgeGraduate::first()->id]);
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => [['graduate_name' => 'A'], ['graduate_name' => 'B'], ['graduate_name' => 'C']]]);

        $this->actingAs($this->user())->get("/hge/uploads/{$upload->id}")
            ->assertInertia(fn ($page) => $page->where('upload.saved_count', 2)->where('upload.applied_count', 1)->where('upload.staged_count', 3));
    }

    public function test_the_original_file_shows_in_the_browser_and_a_template_downloads(): void
    {
        Storage::disk('hge')->put('pdfs/A_2025_1.pdf', '%PDF-1.4 original');
        Storage::disk('hge')->put('templates/A_2025_2.xlsx', 'PK');
        $pdf = HgeUpload::factory()->create(['stored_filename' => 'A_2025_1.pdf', 'path' => 'pdfs/A_2025_1.pdf', 'original_filename' => 'Sample List.pdf']);
        $template = HgeUpload::factory()->create(['stored_filename' => 'A_2025_2.xlsx', 'path' => 'templates/A_2025_2.xlsx', 'original_filename' => 'filled.xlsx']);
        $user = $this->user();

        $this->actingAs($user)->get("/hge/uploads/{$pdf->id}/file")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="Sample List.pdf"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($user)->get("/hge/uploads/{$template->id}/file")->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="filled.xlsx"');
    }

    public function test_a_missing_file_is_a_clean_404(): void
    {
        $upload = HgeUpload::factory()->create();

        $this->actingAs($this->user())->get("/hge/uploads/{$upload->id}/file")->assertNotFound();
    }

    public function test_an_empty_upload_is_removed_to_the_recycle_bin_with_its_file_and_draft(): void
    {
        Storage::disk('hge')->put('pdfs/A_2025_1.pdf', '%PDF-1.4 original');
        $upload = HgeUpload::factory()->create(['stored_filename' => 'A_2025_1.pdf', 'path' => 'pdfs/A_2025_1.pdf', 'extraction_status' => UploadStatus::Draft, 'records_extracted' => 0]);
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => [['graduate_name' => 'A, A']]]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->delete("/hge/uploads/{$upload->id}")->assertRedirect('/hge/school-records');

        $this->assertDatabaseMissing('hge_uploads', ['id' => $upload->id]);
        $this->assertSame(0, HgeDraft::count());
        Storage::disk('hge')->assertMissing('pdfs/A_2025_1.pdf');
        $item = HgeRecycleItem::firstOrFail();
        $this->assertSame('upload', $item->item_type);
        $this->assertSame($upload->id, $item->original_id);
        $this->assertSame($upload->original_filename, $item->label);
        $this->assertNotNull($item->payload['draft']);
        Storage::disk('hge')->assertExists("recycle_bin/{$item->bin_file}");
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.upload.removed']);
    }

    public function test_an_upload_with_records_cannot_be_removed(): void
    {
        $upload = HgeUpload::factory()->create(['records_extracted' => 4]);

        $this->actingAs(User::factory()->admin()->create())->delete("/hge/uploads/{$upload->id}")->assertSessionHas('error');

        $this->assertDatabaseHas('hge_uploads', ['id' => $upload->id]);
        $this->assertSame(0, HgeRecycleItem::count());
        $this->assertSame(0, HgeRecycledGraduate::count());
    }

    public function test_a_user_cannot_remove_an_upload(): void
    {
        $upload = HgeUpload::factory()->create(['records_extracted' => 0]);

        $this->actingAs($this->user())->delete("/hge/uploads/{$upload->id}")->assertForbidden();

        $this->assertDatabaseHas('hge_uploads', ['id' => $upload->id]);
    }

    public function test_the_summary_report_follows_the_filters_and_totals_each_school_year(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => '']);
        HgeUpload::factory()->create(['school_id' => $school->id, 'school_year' => '2025', 'records_extracted' => 10, 'upload_number' => 1]);
        HgeUpload::factory()->create(['school_id' => $school->id, 'school_year' => '2025', 'records_extracted' => 5, 'upload_number' => 2]);
        HgeUpload::factory()->create(['school_id' => $school->id, 'school_year' => '2024', 'records_extracted' => 7]);
        HgeUpload::factory()->create(['records_extracted' => 99]);

        $response = $this->actingAs($this->user())->get("/hge/school-records/report?school_id={$school->id}")->assertOk();
        $copy = tempnam(sys_get_temp_dir(), 'hge').'.xlsx';
        file_put_contents($copy, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $grid = SpreadsheetReader::readXlsx($copy);
        @unlink($copy);

        $this->assertSame('SCHOOL', $grid[5][1]);
        $this->assertSame(['SAMPLE UNIVERSITY', '2024', '7'], [$grid[6][1], $grid[6][2], $grid[6][3]]);
        $this->assertSame(['2025', '15'], [$grid[7][2], $grid[7][3]]);
        $this->assertArrayNotHasKey(8, $grid);
    }

    public function test_every_records_page_needs_a_signed_in_user(): void
    {
        $upload = HgeUpload::factory()->create();

        $this->get('/hge/school-records')->assertRedirect('/login');
        $this->get("/hge/uploads/{$upload->id}")->assertRedirect('/login');
        $this->get("/hge/uploads/{$upload->id}/file")->assertRedirect('/login');
    }
}

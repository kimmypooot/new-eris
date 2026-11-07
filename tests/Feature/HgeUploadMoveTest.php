<?php

namespace Tests\Feature;

use App\Enums\UploadStatus;
use App\Enums\UserRole;
use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HgeUploadMoveTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private HgeSchool $main;

    private HgeSchool $ormoc;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
        $this->admin = User::factory()->admin()->create();
        $this->main = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => '']);
        $this->ormoc = HgeSchool::factory()->create(['school_name' => 'Sample University', 'campus' => 'ORMOC']);
    }

    private function upload(array $attributes = []): HgeUpload
    {
        Storage::disk('hge')->put('pdfs/SAMPLE_UNIVERSITY_2025_1.pdf', '%PDF-1.4');

        return HgeUpload::factory()->create([
            'school_id' => $this->main->id, 'school_year' => '2025', 'upload_number' => 1, 'stored_filename' => 'SAMPLE_UNIVERSITY_2025_1.pdf',
            'path' => 'pdfs/SAMPLE_UNIVERSITY_2025_1.pdf', 'original_filename' => 'my list.pdf', 'extraction_status' => UploadStatus::Reviewed, ...$attributes,
        ]);
    }

    public function test_only_other_active_campuses_of_the_same_school_are_offered(): void
    {
        HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => 'DEAD', 'status' => 'disabled']);
        HgeSchool::factory()->create(['school_name' => 'ANOTHER COLLEGE', 'campus' => '']);
        $upload = $this->upload();

        $this->actingAs($this->admin)->get("/hge/uploads/{$upload->id}")
            ->assertInertia(fn ($page) => $page
                ->has('campuses', 1)
                ->where('campuses.0.campus', 'ORMOC')
                ->has('targets', 2));
    }

    public function test_changing_the_campus_moves_the_records_the_bin_and_the_file(): void
    {
        $upload = $this->upload();
        $graduate = HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $this->main->id]);
        HgeApplication::factory()->create(['graduate_id' => $graduate->id]);
        $binned = HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $this->main->id]);
        app(\App\Support\Hge\GraduateRemoval::class)->remove($binned, $this->admin, 'Test removal');

        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/campus", ['school_id' => $this->ormoc->id])
            ->assertSessionHas('status', fn (string $m) => str_contains($m, 'Moved from SAMPLE UNIVERSITY to Sample University-ORMOC. 1 saved record(s)'));

        $upload->refresh();
        $this->assertSame($this->ormoc->id, $upload->school_id);
        $this->assertSame('SAMPLE_UNIVERSITY_ORMOC_2025_1.pdf', $upload->stored_filename);
        $this->assertSame('pdfs/SAMPLE_UNIVERSITY_ORMOC_2025_1.pdf', $upload->path);
        $this->assertSame('my list.pdf', $upload->original_filename);
        Storage::disk('hge')->assertExists('pdfs/SAMPLE_UNIVERSITY_ORMOC_2025_1.pdf');
        Storage::disk('hge')->assertMissing('pdfs/SAMPLE_UNIVERSITY_2025_1.pdf');
        $this->assertSame($this->ormoc->id, $graduate->fresh()->school_id);
        $this->assertSame($this->ormoc->id, HgeRecycledGraduate::firstOrFail()->school_id);
        $this->assertNotNull($graduate->application()->first());
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.upload.campus_changed', 'subject_id' => $upload->id]);
    }

    public function test_the_number_is_kept_unless_the_target_already_uses_it_that_year(): void
    {
        $upload = $this->upload(['upload_number' => 2, 'stored_filename' => 'SAMPLE_UNIVERSITY_2025_dup01.pdf', 'path' => 'pdfs/SAMPLE_UNIVERSITY_2025_dup01.pdf']);
        Storage::disk('hge')->put('pdfs/SAMPLE_UNIVERSITY_2025_dup01.pdf', 'x');
        HgeUpload::factory()->create(['school_id' => $this->ormoc->id, 'school_year' => '2025', 'upload_number' => 1]);
        HgeUpload::factory()->create(['school_id' => $this->ormoc->id, 'school_year' => '2025', 'upload_number' => 2]);

        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/campus", ['school_id' => $this->ormoc->id])->assertSessionHas('status');

        $this->assertSame(3, $upload->fresh()->upload_number);
        $this->assertSame('SAMPLE_UNIVERSITY_ORMOC_2025_dup02.pdf', $upload->fresh()->stored_filename);
    }

    public function test_a_list_can_be_transferred_to_any_other_active_school(): void
    {
        $other = HgeSchool::factory()->create(['school_name' => 'ANOTHER COLLEGE', 'campus' => '']);
        HgeUpload::factory()->create(['school_id' => $other->id, 'school_year' => '2025', 'upload_number' => 1]);
        $upload = $this->upload();

        $targets = $this->actingAs($this->admin)->get("/hge/uploads/{$upload->id}")->viewData('page')['props']['targets'];
        $this->assertSame([1, 2], collect($targets)->firstWhere('id', $other->id) ? [collect($targets)->firstWhere('id', $other->id)['same_year_uploads'], collect($targets)->firstWhere('id', $other->id)['next_number']] : []);

        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/transfer", ['school_id' => $other->id])->assertSessionHas('status');

        $this->assertSame($other->id, $upload->fresh()->school_id);
        $this->assertSame(2, $upload->fresh()->upload_number);
        $this->assertSame('ANOTHER_COLLEGE_2025_dup01.pdf', $upload->fresh()->stored_filename);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.upload.transferred']);
    }

    public function test_an_upload_with_a_saved_draft_review_cannot_be_transferred_but_can_change_campus(): void
    {
        $other = HgeSchool::factory()->create();
        $upload = $this->upload(['extraction_status' => UploadStatus::Draft]);

        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/transfer", ['school_id' => $other->id])
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'saved draft review'));
        $this->assertSame($this->main->id, $upload->fresh()->school_id);

        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/campus", ['school_id' => $this->ormoc->id])->assertSessionHas('status');
    }

    public function test_a_school_that_is_not_on_the_offered_list_is_refused(): void
    {
        $upload = $this->upload();
        $disabled = HgeSchool::factory()->create(['status' => 'disabled']);
        $unrelated = HgeSchool::factory()->create();

        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/transfer", ['school_id' => $disabled->id])->assertSessionHas('error');
        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/transfer", ['school_id' => $upload->school_id])->assertSessionHas('error');
        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/campus", ['school_id' => $unrelated->id])->assertSessionHas('error');
        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/campus", [])->assertSessionHasErrors('school_id');
        $this->assertSame($this->main->id, $upload->fresh()->school_id);
    }

    public function test_a_clashing_file_name_stops_the_move_and_changes_nothing(): void
    {
        $upload = $this->upload();
        $graduate = HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $this->main->id]);
        Storage::disk('hge')->put('pdfs/SAMPLE_UNIVERSITY_ORMOC_2025_1.pdf', 'someone else');

        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/campus", ['school_id' => $this->ormoc->id])
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'already exists'));

        $this->assertSame($this->main->id, $upload->fresh()->school_id);
        $this->assertSame($this->main->id, $graduate->fresh()->school_id);
        Storage::disk('hge')->assertExists('pdfs/SAMPLE_UNIVERSITY_2025_1.pdf');
    }

    public function test_a_missing_file_does_not_stop_the_move_and_its_names_stay(): void
    {
        $upload = $this->upload();
        Storage::disk('hge')->delete($upload->path);

        $this->actingAs($this->admin)->post("/hge/uploads/{$upload->id}/campus", ['school_id' => $this->ormoc->id])->assertSessionHas('status');

        $this->assertSame($this->ormoc->id, $upload->fresh()->school_id);
        $this->assertSame('SAMPLE_UNIVERSITY_2025_1.pdf', $upload->fresh()->stored_filename);
    }

    public function test_a_user_never_sees_or_uses_the_moves(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);
        $upload = $this->upload();

        $this->actingAs($user)->get("/hge/uploads/{$upload->id}")->assertInertia(fn ($page) => $page->where('campuses', [])->where('targets', []));
        $this->actingAs($user)->post("/hge/uploads/{$upload->id}/campus", ['school_id' => $this->ormoc->id])->assertForbidden();
        $this->actingAs($user)->post("/hge/uploads/{$upload->id}/transfer", ['school_id' => $this->ormoc->id])->assertForbidden();
    }
}

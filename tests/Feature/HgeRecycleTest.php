<?php

namespace Tests\Feature;

use App\Enums\UploadStatus;
use App\Enums\UserRole;
use App\Models\HgeDraft;
use App\Models\HgeGraduate;
use App\Models\HgeOcrKeyword;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeRecycleItem;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\GraduateRemoval;
use App\Support\Hge\UploadRemoval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HgeRecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
        $this->admin = User::factory()->admin()->create();
    }

    private function binnedGraduate(array $attributes = []): HgeRecycledGraduate
    {
        $graduate = HgeGraduate::factory()->create($attributes);
        $graduate->upload->update(['records_extracted' => 5]);
        app(GraduateRemoval::class)->remove($graduate, $this->admin, 'Test removal');

        return HgeRecycledGraduate::where('original_id', $graduate->id)->firstOrFail();
    }

    private function restore(string ...$tokens)
    {
        return $this->actingAs($this->admin)->post('/hge/recycle-bin/restore', ['items' => $tokens]);
    }

    public function test_the_bin_lists_records_and_other_items_together_newest_first(): void
    {
        $old = $this->binnedGraduate(['graduate_name' => 'OLD, RECORD']);
        $old->update(['deleted_at' => now()->subDays(3)]);
        HgeRecycleItem::create(['item_type' => 'school', 'original_id' => 9, 'label' => 'GONE COLLEGE', 'details' => 'Tacloban', 'payload' => [], 'deleted_at' => now()->subDay(), 'deleted_reason' => 'School removed']);
        $this->binnedGraduate(['graduate_name' => 'NEW, RECORD']);

        $this->actingAs($this->admin)->get('/hge/recycle-bin')
            ->assertInertia(fn ($page) => $page
                ->component('Hge/Recycle/Index')
                ->where('items.total', 3)
                ->where('items.data.0.title', 'NEW, RECORD')
                ->where('items.data.1.title', 'GONE COLLEGE')
                ->where('items.data.1.type', 'School')
                ->where('items.data.2.token', "record:{$old->id}"));
    }

    public function test_it_filters_by_name_type_and_how_a_record_was_removed(): void
    {
        $this->binnedGraduate(['graduate_name' => 'ALPHA, ONE']);
        HgeRecycleItem::create(['item_type' => 'ocr_keyword', 'original_id' => 1, 'label' => 'BSAB', 'details' => '', 'payload' => [], 'deleted_at' => now()]);
        HgeRecycledGraduate::first()->update(['deleted_via' => 'duplicate_cleanup']);

        $get = fn (string $query) => $this->actingAs($this->admin)->get("/hge/recycle-bin?{$query}")->viewData('page')['props']['items']['data'];

        $this->assertCount(1, $get('name=alpha'));
        $this->assertSame('ocr_keyword', $get('type=ocr_keyword')[0]['kind']);
        $this->assertSame('record', $get('type=record')[0]['kind']);
        $this->assertCount(1, $get('via=duplicate_cleanup'));
        $this->assertCount(0, $get('via=manual'));
        $this->assertCount(2, $get('via=nonsense'));
    }

    public function test_a_removed_record_comes_back_under_its_own_id_and_the_upload_count_rises(): void
    {
        $bin = $this->binnedGraduate(['graduate_name' => 'COMING, BACK', 'graduation_year' => 2025]);
        $upload = HgeUpload::findOrFail($bin->upload_id);
        $this->assertSame(4, $upload->records_extracted);

        $this->restore("record:{$bin->id}")->assertSessionHas('status', '1 item(s) restored.');

        $restored = HgeGraduate::findOrFail($bin->original_id);
        $this->assertSame('COMING, BACK', $restored->graduate_name);
        $this->assertSame(2025, $restored->graduation_year);
        $this->assertSame(5, $upload->fresh()->records_extracted);
        $this->assertSame(0, HgeRecycledGraduate::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.record.restored']);
    }

    public function test_a_record_cannot_be_restored_when_its_id_or_parents_are_gone(): void
    {
        $taken = $this->binnedGraduate();
        HgeGraduate::factory()->create(['id' => $taken->original_id]);
        $orphan = $this->binnedGraduate();
        HgeUpload::whereKey($orphan->upload_id)->first()->graduates()->delete();
        HgeUpload::whereKey($orphan->upload_id)->delete();

        $this->restore("record:{$taken->id}")->assertSessionHas('error', fn (string $m) => str_contains($m, 'already exists'));
        $this->restore("record:{$orphan->id}")->assertSessionHas('error', fn (string $m) => str_contains($m, 'no longer exists'));
        $this->assertSame(2, HgeRecycledGraduate::count());
    }

    public function test_a_removed_upload_comes_back_with_its_file_and_draft(): void
    {
        Storage::disk('hge')->put('pdfs/A_2025_1.pdf', '%PDF-1.4 original');
        $upload = HgeUpload::factory()->create(['stored_filename' => 'A_2025_1.pdf', 'path' => 'pdfs/A_2025_1.pdf', 'extraction_status' => UploadStatus::Draft, 'records_extracted' => 0, 'upload_number' => 1]);
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => [['graduate_name' => 'A, A']], 'removals' => [['reason' => 'x']]]);
        app(UploadRemoval::class)->remove($upload, $this->admin);
        $item = HgeRecycleItem::firstOrFail();

        $this->restore("item:{$item->id}")->assertSessionHas('status');

        $back = HgeUpload::findOrFail($upload->id);
        $this->assertSame(UploadStatus::Draft, $back->extraction_status);
        $this->assertSame('pdfs/A_2025_1.pdf', $back->path);
        $this->assertSame([['graduate_name' => 'A, A']], HgeDraft::firstOrFail()->rows);
        Storage::disk('hge')->assertExists('pdfs/A_2025_1.pdf');
        Storage::disk('hge')->assertMissing("recycle_bin/{$item->bin_file}");
        $this->assertSame(0, HgeRecycleItem::count());
    }

    public function test_an_upload_snapshot_from_the_old_system_can_be_restored(): void
    {
        $school = HgeSchool::factory()->create();
        Storage::disk('hge')->put('recycle_bin/abc123_SLSU_2024_1.pdf', '%PDF-1.4 legacy');
        $item = HgeRecycleItem::create([
            'item_type' => 'upload', 'original_id' => 201, 'label' => 'SLSU- SAN JUAN  2024.pdf', 'details' => '', 'bin_file' => 'abc123_SLSU_2024_1.pdf', 'deleted_at' => now(),
            'payload' => ['upload' => [
                'id' => 201, 'school_id' => $school->id, 'school_year' => '2024', 'original_filename' => 'SLSU- SAN JUAN  2024.pdf', 'stored_filename' => 'SLSU_2024_1.pdf',
                'file_path' => 'C:\\xampp\\htdocs\\hge_masterlist\\storage\\pdfs\\SLSU_2024_1.pdf', 'file_size' => 95610, 'file_hash' => str_repeat('a', 64), 'uploaded_by' => 34, 'upload_number' => 1,
                'extraction_status' => 'reviewed', 'records_extracted' => 0, 'total_pages' => null, 'extracted_through_page' => 0, 'uploaded_at' => '2026-09-20 10:00:00', 'updated_at' => '2026-09-21 10:00:00',
            ], 'draft' => ['rows_json' => '[{"graduate_name":"LEGACY, ROW"}]', 'saved_by' => 34]],
        ]);

        $this->restore("item:{$item->id}")->assertSessionHas('status');

        $upload = HgeUpload::findOrFail(201);
        $this->assertSame('pdfs/SLSU_2024_1.pdf', $upload->path);
        $this->assertSame('2026-09-20', $upload->created_at->toDateString());
        $this->assertNull($upload->uploaded_by);
        $this->assertSame('LEGACY, ROW', HgeDraft::firstOrFail()->rows[0]['graduate_name']);
        Storage::disk('hge')->assertExists('pdfs/SLSU_2024_1.pdf');
    }

    public function test_an_upload_is_not_restored_over_a_clash_or_without_its_file(): void
    {
        $upload = HgeUpload::factory()->create(['records_extracted' => 0, 'stored_filename' => 'A_2025_1.pdf', 'path' => 'pdfs/A_2025_1.pdf']);
        Storage::disk('hge')->put('pdfs/A_2025_1.pdf', 'x');
        app(UploadRemoval::class)->remove($upload, $this->admin);
        $item = HgeRecycleItem::firstOrFail();

        Storage::disk('hge')->put('pdfs/A_2025_1.pdf', 'someone else');
        $this->restore("item:{$item->id}")->assertSessionHas('error', fn (string $m) => str_contains($m, 'could not be put back'));

        Storage::disk('hge')->delete('pdfs/A_2025_1.pdf');
        HgeUpload::factory()->create(['school_id' => $upload->school_id, 'school_year' => $upload->school_year, 'upload_number' => $upload->upload_number]);
        $this->restore("item:{$item->id}")->assertSessionHas('error', fn (string $m) => str_contains($m, 'Another upload now uses'));

        $this->assertSame(1, HgeRecycleItem::count());
        Storage::disk('hge')->assertExists("recycle_bin/{$item->bin_file}");
    }

    public function test_a_school_and_a_keyword_come_back_but_not_over_what_exists(): void
    {
        $school = HgeRecycleItem::create(['item_type' => 'school', 'original_id' => 70, 'label' => 'BACK COLLEGE', 'details' => '', 'deleted_at' => now(), 'payload' => ['school' => ['school_name' => 'BACK COLLEGE', 'address' => 'TACLOBAN', 'campus' => '', 'status' => 'active']]]);
        $keyword = HgeRecycleItem::create(['item_type' => 'ocr_keyword', 'original_id' => 8, 'label' => 'BSAB', 'details' => '', 'deleted_at' => now(), 'payload' => ['keyword' => ['keyword' => 'BSAB', 'created_by' => 999]]]);

        $this->restore("item:{$school->id}", "item:{$keyword->id}")->assertSessionHas('status', '2 item(s) restored.');

        $this->assertSame('TACLOBAN', HgeSchool::findOrFail(70)->address);
        $this->assertSame($this->admin->id, HgeOcrKeyword::findOrFail(8)->created_by);

        $again = HgeRecycleItem::create(['item_type' => 'school', 'original_id' => 71, 'label' => 'BACK COLLEGE', 'details' => '', 'deleted_at' => now(), 'payload' => ['school' => ['school_name' => 'BACK COLLEGE', 'campus' => '']]]);
        $this->restore("item:{$again->id}")->assertSessionHas('error', fn (string $m) => str_contains($m, 'already exists'));
    }

    public function test_a_staff_account_cannot_be_restored_here(): void
    {
        $item = HgeRecycleItem::create(['item_type' => 'user', 'original_id' => 3, 'label' => 'old.user', 'details' => '', 'deleted_at' => now(), 'payload' => []]);

        $this->restore("item:{$item->id}")->assertSessionHas('error', fn (string $m) => str_contains($m, 'managed in IMIS'));
    }

    public function test_deleting_permanently_needs_a_reason_and_removes_the_binned_file_too(): void
    {
        $bin = $this->binnedGraduate();
        Storage::disk('hge')->put('recycle_bin/file.pdf', 'x');
        $item = HgeRecycleItem::create(['item_type' => 'upload', 'original_id' => 1, 'label' => 'list.pdf', 'details' => '', 'bin_file' => 'file.pdf', 'payload' => [], 'deleted_at' => now()]);
        $tokens = ["record:{$bin->id}", "item:{$item->id}"];

        $this->actingAs($this->admin)->delete('/hge/recycle-bin', ['items' => $tokens, 'reason' => 'N/A'])->assertSessionHasErrors('reason');
        $this->assertSame(1, HgeRecycleItem::count());

        $this->actingAs($this->admin)->delete('/hge/recycle-bin', ['items' => $tokens, 'reason' => 'Kept long enough'])->assertSessionHas('status', '2 item(s) deleted permanently.');

        $this->assertSame(0, HgeRecycledGraduate::count() + HgeRecycleItem::count());
        Storage::disk('hge')->assertMissing('recycle_bin/file.pdf');
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.record.purged']);
    }

    public function test_tokens_are_checked_and_a_missing_item_is_reported(): void
    {
        $this->actingAs($this->admin)->post('/hge/recycle-bin/restore', ['items' => ['../etc', 'record:abc']])->assertSessionHasErrors('items.0');
        $this->actingAs($this->admin)->post('/hge/recycle-bin/restore', [])->assertSessionHasErrors('items');
        $this->restore('record:99999')->assertSessionHas('error', 'Recycle bin item not found.');
        $this->actingAs($this->admin)->delete('/hge/recycle-bin', ['items' => ['item:99999'], 'reason' => 'Clean up'])->assertSessionHas('error', 'Nothing was deleted.');
    }

    public function test_only_an_administrator_uses_the_bin(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);
        $bin = $this->binnedGraduate();

        $this->actingAs($user)->get('/hge/recycle-bin')->assertForbidden();
        $this->actingAs($user)->post('/hge/recycle-bin/restore', ['items' => ["record:{$bin->id}"]])->assertForbidden();
        $this->actingAs($user)->delete('/hge/recycle-bin', ['items' => ["record:{$bin->id}"], 'reason' => 'Clean up'])->assertForbidden();
        $this->assertSame(1, HgeRecycledGraduate::count());
    }
}

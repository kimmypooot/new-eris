<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CopiRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CopiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Juan Dela Cruz',
            'subjects' => ['Last Name', 'Date of Birth'],
            'docket_no' => 'D-0001',
            'reso_no' => '260123',
            'date_reso' => '2026-03-04',
            'decision' => 'Granted',
            'error' => 'Dela Cruz',
            'correction' => 'De la Cruz',
            'remarks' => null,
            'resolution_file' => UploadedFile::fake()->create('reso.pdf', 100, 'application/pdf'),
            ...$overrides,
        ];
    }

    public function test_only_an_admin_can_open_copi(): void
    {
        $this->actingAs(User::factory()->create())->get('/copi')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/copi')->assertOk();
    }

    public function test_a_record_is_added_with_its_file_in_the_legacy_layout(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/copi', $this->payload())->assertSessionHasNoErrors();

        $record = CopiRecord::sole();
        $this->assertSame(['Last Name', 'Date of Birth'], $record->subjects);
        $this->assertSame($admin->id, $record->created_by);
        $this->assertSame('copi/2026-03-04/260123/Juan Dela Cruz - D-0001.pdf', $record->file_path);
        Storage::disk('local')->assertExists($record->file_path);
    }

    public function test_a_record_needs_its_fields_a_known_subject_and_a_document(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->admin()->create());

        $this->post('/copi', $this->payload(['name' => '', 'subjects' => ['Shoe Size'], 'resolution_file' => null]))
            ->assertSessionHasErrors(['name', 'subjects.0', 'resolution_file']);
        $this->post('/copi', $this->payload(['resolution_file' => UploadedFile::fake()->create('reso.exe', 10)]))
            ->assertSessionHasErrors('resolution_file');

        $this->assertSame(0, CopiRecord::count());
    }

    public function test_an_edit_keeps_the_file_unless_a_new_one_is_sent(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->admin()->create());
        $this->post('/copi', $this->payload());
        $record = CopiRecord::sole();
        $original = $record->file_path;

        $this->put("/copi/{$record->id}", $this->payload(['correction' => 'Dela Cruz Jr.', 'resolution_file' => null]))->assertSessionHasNoErrors();
        $this->assertSame($original, $record->fresh()->file_path);
        $this->assertSame('Dela Cruz Jr.', $record->fresh()->correction);

        $this->put("/copi/{$record->id}", $this->payload(['resolution_file' => UploadedFile::fake()->create('new.docx', 10)]));
        $this->assertSame('copi/2026-03-04/260123/Juan Dela Cruz - D-0001.docx', $record->fresh()->file_path);
        Storage::disk('local')->assertMissing($original);
        Storage::disk('local')->assertExists($record->fresh()->file_path);
    }

    public function test_deleting_a_record_deletes_its_file(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->admin()->create());
        $this->post('/copi', $this->payload());
        $record = CopiRecord::sole();

        $this->delete("/copi/{$record->id}");

        $this->assertSame(0, CopiRecord::count());
        Storage::disk('local')->assertMissing($record->file_path);
        $this->assertTrue(AuditLog::where('action', 'copi.deleted')->exists());
    }

    public function test_the_file_is_served_to_an_admin_and_audited(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->admin()->create());
        $this->post('/copi', $this->payload());
        $record = CopiRecord::sole();

        $this->get("/copi/{$record->id}/file")->assertOk()->assertDownload('Juan Dela Cruz - D-0001.pdf');
        $this->assertTrue(AuditLog::where('action', 'copi.file.downloaded')->exists());

        $record->update(['file_path' => null]);
        $this->get("/copi/{$record->id}/file")->assertNotFound();
    }

    public function test_a_user_cannot_change_or_download_copi_records(): void
    {
        $record = CopiRecord::factory()->create(['file_path' => 'copi/x.pdf']);
        $this->actingAs(User::factory()->create());

        $this->post('/copi', $this->payload())->assertForbidden();
        $this->delete("/copi/{$record->id}")->assertForbidden();
        $this->get("/copi/{$record->id}/file")->assertForbidden();
    }

    public function test_the_list_searches(): void
    {
        CopiRecord::factory()->create(['name' => 'Maria Santos']);
        CopiRecord::factory()->create(['name' => 'Pedro Reyes']);

        $this->actingAs(User::factory()->admin()->create())->get('/copi?search=Santos')
            ->assertInertia(fn ($page) => $page->has('records.data', 1)->where('records.data.0.name', 'Maria Santos'));
    }
}

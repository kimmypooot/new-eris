<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Models\User;
use App\Support\Osus\DuplicateChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OsusDuplicateCheckerTest extends TestCase
{
    use RefreshDatabase;

    private function upload(User $user, string $csv = "Name,Cert\nAna,1\nBen,1\nCid,2\nDan,\nEve,\nFay,1\n"): OsusTask
    {
        Storage::fake('local');

        $this->actingAs($user)
            ->post('/osus/duplicate-checker', ['file' => UploadedFile::fake()->createWithContent('people.csv', $csv)])
            ->assertRedirect();

        return OsusTask::where('module', DuplicateChecker::MODULE)->latest('id')->firstOrFail();
    }

    public function test_only_an_admin_can_open_the_tool(): void
    {
        $this->actingAs(User::factory()->create())->get('/osus/duplicate-checker')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/osus/duplicate-checker')->assertOk();
    }

    public function test_an_upload_becomes_a_task_held_by_the_uploader(): void
    {
        $admin = User::factory()->admin()->create();

        $task = $this->upload($admin);

        $this->assertSame($admin->id, $task->editor_id);
        $this->assertSame($admin->id, $task->permission_owner_id);
        $this->assertSame(6, $task->row_count);
        $this->assertSame(['Name', 'Cert'], $task->payload['headers']);
        $this->assertSame('people', $task->label);
        Storage::disk('local')->assertExists(OsusTaskUpload::firstOrFail()->path);
        $this->assertTrue(AuditLog::where('action', 'osus.duplicate_checker.uploaded')->exists());
    }

    public function test_a_file_with_only_a_header_is_refused(): void
    {
        Storage::fake('local');

        $this->actingAs(User::factory()->admin()->create())
            ->post('/osus/duplicate-checker', ['file' => UploadedFile::fake()->createWithContent('empty.csv', "Name,Cert\n")])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, OsusTask::count());
    }

    public function test_the_scan_groups_repeated_values_and_ignores_blanks(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/duplicate-checker/{$task->id}/column", ['column' => 'Cert'])->assertRedirect();

        $this->actingAs($admin)->get("/osus/duplicate-checker/{$task->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.groups', 1)
                ->where('summary.duplicate_rows', 3)
                ->where('summary.unique_rows', 3)
                ->where('groups.data.0.value', '1')
                ->where('groups.data.0.rows.0.number', 2));
    }

    public function test_an_unknown_column_is_refused(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/duplicate-checker/{$task->id}/column", ['column' => 'cert'])->assertSessionHasErrors('column');
    }

    public function test_saved_edits_change_the_cells_and_the_groups(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);
        $this->actingAs($admin)->put("/osus/duplicate-checker/{$task->id}/column", ['column' => 'Cert']);

        $this->actingAs($admin)->put("/osus/duplicate-checker/{$task->id}/cells", ['cells' => [
            ['row' => 0, 'column' => 1, 'value' => '10'],
            ['row' => 5, 'column' => 1, 'value' => '11'],
        ]])->assertRedirect();

        $this->assertSame('10', $task->refresh()->payload['data'][0][1]);
        $this->actingAs($admin)->get("/osus/duplicate-checker/{$task->id}")
            ->assertInertia(fn ($page) => $page->where('summary.groups', 0));
    }

    public function test_an_edit_outside_the_file_is_refused(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/duplicate-checker/{$task->id}/cells", ['cells' => [['row' => 99, 'column' => 0, 'value' => 'x']]])
            ->assertSessionHasErrors('cells');
    }

    public function test_someone_else_cannot_open_or_change_a_held_task(): void
    {
        $owner = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $task = $this->upload($owner);

        $this->actingAs($other)->get("/osus/duplicate-checker/{$task->id}")->assertRedirect('/osus/duplicate-checker')->assertSessionHasErrors('task');
        $this->actingAs($other)->put("/osus/duplicate-checker/{$task->id}/cells", ['cells' => [['row' => 0, 'column' => 0, 'value' => 'x']]])->assertForbidden();
        $this->actingAs($other)->get("/osus/duplicate-checker/{$task->id}/download")->assertForbidden();
        $this->actingAs($other)->delete("/osus/duplicate-checker/{$task->id}")->assertForbidden();

        $this->assertSame($owner->id, $task->refresh()->editor_id);
    }

    public function test_the_edited_file_downloads_as_a_workbook_and_is_logged(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $response = $this->actingAs($admin)->get("/osus/duplicate-checker/{$task->id}/download")->assertOk();

        $this->assertStringContainsString('people_edited.xlsx', $response->headers->get('content-disposition'));
        $this->assertTrue(AuditLog::where('action', 'osus.duplicate_checker.downloaded')->exists());
    }

    public function test_deleting_a_task_removes_its_file(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);
        $path = OsusTaskUpload::firstOrFail()->path;

        $this->actingAs($admin)->delete("/osus/duplicate-checker/{$task->id}")->assertRedirect('/osus/duplicate-checker');

        $this->assertSame(0, OsusTask::count());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_a_task_of_another_tool_is_not_found_here(): void
    {
        $admin = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($admin)->create(['module' => 'mi_checker']);

        $this->actingAs($admin)->get("/osus/duplicate-checker/{$task->id}")->assertNotFound();
    }
}

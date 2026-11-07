<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Models\User;
use App\Support\Osus\DataEditor;
use App\Support\Osus\Grid;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OsusDataEditorTest extends TestCase
{
    use RefreshDatabase;

    private function upload(User $user, string $csv = "Name,Cert\nAna,1\nBen,2\nCid,3\nDan,4\n"): OsusTask
    {
        Storage::fake('local');

        $this->actingAs($user)
            ->post('/osus/data-editor', ['file' => UploadedFile::fake()->createWithContent('people.csv', $csv)])
            ->assertRedirect();

        return OsusTask::where('module', DataEditor::MODULE)->latest('id')->firstOrFail();
    }

    public function test_only_an_admin_can_open_the_tool(): void
    {
        $this->actingAs(User::factory()->create())->get('/osus/data-editor')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/osus/data-editor')->assertOk();
    }

    public function test_an_upload_becomes_a_task_held_by_the_uploader(): void
    {
        $admin = User::factory()->admin()->create();

        $task = $this->upload($admin);

        $this->assertSame($admin->id, $task->permission_owner_id);
        $this->assertSame(4, $task->row_count);
        $this->assertSame([], $task->payload['deleted']);
        Storage::disk('local')->assertExists(OsusTaskUpload::firstOrFail()->path);
        $this->assertTrue(AuditLog::where('action', 'osus.data_editor.uploaded')->exists());
    }

    public function test_a_file_with_only_a_header_is_refused(): void
    {
        Storage::fake('local');

        $this->actingAs(User::factory()->admin()->create())
            ->post('/osus/data-editor', ['file' => UploadedFile::fake()->createWithContent('e.csv', "Name\n")])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, OsusTask::count());
    }

    public function test_the_page_lists_rows_with_their_place_and_filters_by_search(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->get("/osus/data-editor/{$task->id}?search=cid")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.index', 2)
                ->where('rows.data.0.cells.0', 'Cid')
                ->where('total_rows', 4));
    }

    public function test_edits_are_saved_and_one_outside_the_file_changes_nothing(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/data-editor/{$task->id}/cells", ['cells' => [['row' => 0, 'column' => 0, 'value' => ' Anna ']]])->assertRedirect();
        $this->assertSame('Anna', $task->refresh()->payload['data'][0][0]);

        $this->actingAs($admin)->put("/osus/data-editor/{$task->id}/cells", ['cells' => [
            ['row' => 1, 'column' => 0, 'value' => 'Changed'],
            ['row' => 99, 'column' => 0, 'value' => 'x'],
        ]])->assertSessionHasErrors('cells');
        $this->assertSame('Ben', $task->refresh()->payload['data'][1][0]);
    }

    public function test_deleted_rows_wait_in_the_deleted_list_and_can_be_restored(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->post("/osus/data-editor/{$task->id}/rows/delete", ['rows' => [1, 2]])->assertRedirect();

        $task->refresh();
        $this->assertSame(2, $task->row_count);
        $this->assertSame(['Ana', 'Dan'], array_column($task->payload['data'], 0));
        $this->assertSame(['Ben', 'Cid'], array_map(fn ($entry) => $entry['row'][0], $task->payload['deleted']));

        $this->actingAs($admin)->post("/osus/data-editor/{$task->id}/rows/restore", ['rows' => [0]])->assertRedirect();

        $task->refresh();
        $this->assertSame(['Ana', 'Dan', 'Ben'], array_column($task->payload['data'], 0));
        $this->assertSame(['Cid'], array_map(fn ($entry) => $entry['row'][0], $task->payload['deleted']));
        $this->assertTrue(AuditLog::where('action', 'osus.data_editor.rows_restored')->exists());
    }

    public function test_deleting_or_restoring_a_row_that_is_not_there_changes_nothing(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->post("/osus/data-editor/{$task->id}/rows/delete", ['rows' => [0, 9]])->assertSessionHasErrors('rows');
        $this->actingAs($admin)->post("/osus/data-editor/{$task->id}/rows/restore", ['rows' => [0]])->assertSessionHasErrors('rows');

        $this->assertSame(4, $task->refresh()->row_count);
    }

    public function test_the_deleted_list_pages_downloads_and_clears(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);
        $this->actingAs($admin)->post("/osus/data-editor/{$task->id}/rows/delete", ['rows' => [3]]);

        $this->actingAs($admin)->get("/osus/data-editor/{$task->id}/deleted")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.cells.0', 'Dan')->where('deleted_count', 1));

        $file = $this->actingAs($admin)->get("/osus/data-editor/{$task->id}/download-deleted")->assertOk()->baseResponse->getFile()->getPathname();
        $this->assertSame([['Name', 'Cert'], ['Dan', '4']], Grid::read($file, 'deleted.xlsx')['rows']);

        $this->actingAs($admin)->delete("/osus/data-editor/{$task->id}/deleted")->assertRedirect("/osus/data-editor/{$task->id}");
        $this->assertSame([], $task->refresh()->payload['deleted']);
    }

    public function test_the_edited_file_downloads_as_a_workbook(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $response = $this->actingAs($admin)->get("/osus/data-editor/{$task->id}/download")->assertOk();

        $this->assertStringContainsString('people_edited.xlsx', $response->headers->get('content-disposition'));
        $this->assertCount(5, Grid::read($response->baseResponse->getFile()->getPathname(), 'x.xlsx')['rows']);
        $this->assertTrue(AuditLog::where('action', 'osus.data_editor.downloaded')->exists());
    }

    public function test_someone_else_cannot_open_or_change_a_held_file(): void
    {
        $owner = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $task = $this->upload($owner);

        $this->actingAs($other)->get("/osus/data-editor/{$task->id}")->assertRedirect('/osus/data-editor')->assertSessionHasErrors('task');
        $this->actingAs($other)->get("/osus/data-editor/{$task->id}/deleted")->assertForbidden();
        $this->actingAs($other)->put("/osus/data-editor/{$task->id}/cells", ['cells' => [['row' => 0, 'column' => 0, 'value' => 'x']]])->assertForbidden();
        $this->actingAs($other)->post("/osus/data-editor/{$task->id}/rows/delete", ['rows' => [0]])->assertForbidden();
        $this->actingAs($other)->get("/osus/data-editor/{$task->id}/download")->assertForbidden();
        $this->actingAs($other)->delete("/osus/data-editor/{$task->id}")->assertForbidden();

        $this->assertSame(4, $task->refresh()->row_count);
    }

    public function test_deleting_a_task_removes_its_file(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);
        $path = OsusTaskUpload::firstOrFail()->path;

        $this->actingAs($admin)->delete("/osus/data-editor/{$task->id}")->assertRedirect('/osus/data-editor');

        $this->assertSame(0, OsusTask::count());
        Storage::disk('local')->assertMissing($path);
    }
}

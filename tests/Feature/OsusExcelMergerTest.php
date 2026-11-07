<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Models\User;
use App\Support\Osus\ExcelMerger;
use App\Support\Osus\Grid;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OsusExcelMergerTest extends TestCase
{
    use RefreshDatabase;

    private function csv(string $name, string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function merge(User $user, ?array $files = null): OsusTask
    {
        Storage::fake('local');

        $this->actingAs($user)
            ->post('/osus/excel-merger', ['files' => $files ?? [
                $this->csv('a.csv', "Name,Cert\nAna,1\nBen,2\n"),
                $this->csv('b.csv', "name , cert\nCid,3\n"),
                $this->csv('c.csv', "Other,Thing\nX,Y\n"),
            ]])
            ->assertRedirect();

        return OsusTask::where('module', ExcelMerger::MODULE)->latest('id')->firstOrFail();
    }

    public function test_only_an_admin_can_open_the_tool(): void
    {
        $this->actingAs(User::factory()->create())->get('/osus/excel-merger')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/osus/excel-merger')->assertOk();
    }

    public function test_files_with_the_same_header_are_merged_and_others_skipped(): void
    {
        $admin = User::factory()->admin()->create();

        $task = $this->merge($admin);

        $this->assertSame(3, $task->row_count);
        $this->assertSame($admin->id, $task->permission_owner_id);
        $this->assertSame([true, true, false], array_column($task->payload['stats'], 'ok'));
        $this->assertSame(3, OsusTaskUpload::count());
        $this->assertTrue(AuditLog::where('action', 'osus.excel_merger.created')->exists());
    }

    public function test_at_least_two_files_are_needed(): void
    {
        Storage::fake('local');

        $this->actingAs(User::factory()->admin()->create())
            ->post('/osus/excel-merger', ['files' => [$this->csv('a.csv', "Name\nAna\n")]])
            ->assertSessionHasErrors('files');
    }

    public function test_nothing_is_stored_when_there_is_nothing_to_merge(): void
    {
        Storage::fake('local');

        $this->actingAs(User::factory()->admin()->create())
            ->post('/osus/excel-merger', ['files' => [$this->csv('a.csv', "Name\n"), $this->csv('b.csv', "Name\n")]])
            ->assertSessionHasErrors('files');

        $this->assertSame(0, OsusTask::count());
        $this->assertSame(0, OsusTaskUpload::count());
    }

    public function test_the_download_holds_the_header_once_and_every_merged_row(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->merge($admin);

        $response = $this->actingAs($admin)->get("/osus/excel-merger/{$task->id}/download")->assertOk();

        $file = $response->baseResponse->getFile()->getPathname();
        $rows = Grid::read($file, 'merged.xlsx')['rows'];

        $this->assertSame([['Name', 'Cert'], ['Ana', '1'], ['Ben', '2'], ['Cid', '3']], $rows);
        $this->assertTrue(AuditLog::where('action', 'osus.excel_merger.downloaded')->exists());
    }

    public function test_a_file_can_be_added_and_removed(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->merge($admin);

        $this->actingAs($admin)->post("/osus/excel-merger/{$task->id}/files", ['files' => [$this->csv('d.csv', "Name,Cert\nDee,4\nEli,5\n")]])->assertRedirect();
        $this->assertSame(5, $task->refresh()->row_count);

        $key = $task->payload['files'][3]['upload_key'];
        $this->actingAs($admin)->delete("/osus/excel-merger/{$task->id}/files/{$key}")->assertRedirect();

        $this->assertSame(3, $task->refresh()->row_count);
        $this->assertSame(3, OsusTaskUpload::count());
    }

    public function test_a_merge_cannot_be_cut_below_two_files(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->merge($admin, [$this->csv('a.csv', "N\n1\n"), $this->csv('b.csv', "N\n2\n")]);
        $key = $task->payload['files'][0]['upload_key'];

        $this->actingAs($admin)->delete("/osus/excel-merger/{$task->id}/files/{$key}")->assertSessionHasErrors('files');

        $this->assertCount(2, $task->refresh()->payload['files']);
    }

    public function test_a_bad_added_file_leaves_the_merge_as_it_was(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->merge($admin);

        $this->actingAs($admin)->post("/osus/excel-merger/{$task->id}/files", ['files' => [$this->csv('e.xlsx', 'this is not a workbook')]])->assertSessionHasErrors('files');

        $this->assertSame(3, $task->refresh()->row_count);
        $this->assertSame(3, OsusTaskUpload::count());
    }

    public function test_someone_else_cannot_open_or_change_a_held_merge(): void
    {
        $owner = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $task = $this->merge($owner);

        $this->actingAs($other)->get("/osus/excel-merger/{$task->id}")->assertRedirect('/osus/excel-merger')->assertSessionHasErrors('task');
        $this->actingAs($other)->get("/osus/excel-merger/{$task->id}/download")->assertForbidden();
        $this->actingAs($other)->post("/osus/excel-merger/{$task->id}/files", ['files' => [$this->csv('d.csv', "Name,Cert\nDee,4\n")]])->assertForbidden();
        $this->actingAs($other)->delete("/osus/excel-merger/{$task->id}")->assertForbidden();
    }

    public function test_deleting_a_merge_removes_its_files(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->merge($admin);
        $paths = OsusTaskUpload::pluck('path');

        $this->actingAs($admin)->delete("/osus/excel-merger/{$task->id}")->assertRedirect('/osus/excel-merger');

        $this->assertSame(0, OsusTask::count());
        $this->assertSame(0, OsusTaskUpload::count());
        $paths->each(fn (string $path) => Storage::disk('local')->assertMissing($path));
    }

    public function test_the_show_page_lists_how_each_file_took_part(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->merge($admin);

        $this->actingAs($admin)->get("/osus/excel-merger/{$task->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('files', 3)->where('files.2.ok', false)->where('total_rows', 3));
    }
}

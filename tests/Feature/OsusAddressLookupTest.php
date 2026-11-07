<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Models\User;
use App\Support\Osus\AddressLookup;
use App\Support\Osus\Grid;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OsusAddressLookupTest extends TestCase
{
    use RefreshDatabase;

    private const MASTER = "Full Name,Address\nAna  Cruz,1 Main St\nben reyes,2 Side St\nANA CRUZ,Duplicate St\nCid Luna,\n";

    private const SUBSET = "Name,Cert\nana cruz,1\nBen Reyes,2\nCid Luna,3\nDan Soto,4\n";

    /**
     * @param  array<string, string>  $extra
     */
    private function lookup(User $user, array $extra = [], string $master = self::MASTER, string $subset = self::SUBSET): OsusTask
    {
        Storage::fake('local');

        $this->actingAs($user)->post('/osus/address-lookup', [
            'master_file' => UploadedFile::fake()->createWithContent('master.csv', $master),
            'subset_file' => UploadedFile::fake()->createWithContent('subset.csv', $subset),
            ...$extra,
        ])->assertRedirect();

        return OsusTask::where('module', AddressLookup::MODULE)->latest('id')->firstOrFail();
    }

    public function test_only_an_admin_can_open_the_tool(): void
    {
        $this->actingAs(User::factory()->create())->get('/osus/address-lookup')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/osus/address-lookup')->assertOk();
    }

    public function test_names_match_ignoring_case_and_spaces_and_the_first_master_row_wins(): void
    {
        $admin = User::factory()->admin()->create();

        $task = $this->lookup($admin);

        $this->assertSame(4, $task->row_count);
        $this->assertSame(['matched' => 2, 'unmatched' => 2], $task->payload['stats']);
        $this->assertSame($admin->id, $task->permission_owner_id);
        $this->assertSame(2, OsusTaskUpload::count());
        $this->assertTrue(AuditLog::where('action', 'osus.address_lookup.created')->exists());
    }

    public function test_the_download_adds_an_address_column_to_the_subset(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->lookup($admin);

        $response = $this->actingAs($admin)->get("/osus/address-lookup/{$task->id}/download")->assertOk();

        $this->assertStringContainsString('subset_with_address.xlsx', $response->headers->get('content-disposition'));
        $this->assertSame([
            ['Name', 'Cert', 'Address'],
            ['ana cruz', '1', '1 Main St'],
            ['Ben Reyes', '2', '2 Side St'],
            ['Cid Luna', '3', ''],
            ['Dan Soto', '4', ''],
        ], Grid::read($response->baseResponse->getFile()->getPathname(), 'x.xlsx')['rows']);
    }

    public function test_columns_can_be_named_by_header_or_by_number(): void
    {
        $admin = User::factory()->admin()->create();

        $task = $this->lookup($admin, ['master_name' => 'who', 'master_address' => '3', 'subset_name' => '1'], "id,who,home\n1,Ana Cruz,1 Main St\n", "Name\nAna Cruz\n");

        $this->assertSame(1, $task->payload['stats']['matched']);
    }

    public function test_a_column_that_cannot_be_found_is_reported_and_nothing_is_stored(): void
    {
        Storage::fake('local');

        $this->actingAs(User::factory()->admin()->create())->post('/osus/address-lookup', [
            'master_file' => UploadedFile::fake()->createWithContent('m.csv', "Who,Where\nAna,X\n"),
            'subset_file' => UploadedFile::fake()->createWithContent('s.csv', "Name\nAna\n"),
        ])->assertSessionHasErrors('master_file');

        $this->assertSame(0, OsusTask::count());
        $this->assertSame(0, OsusTaskUpload::count());
    }

    public function test_the_columns_can_be_changed_and_a_bad_choice_changes_nothing(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->lookup($admin, [], "Name,Address,Other\nAna Cruz,1 Main St,Alt St\n", "Name\nAna Cruz\n");

        $this->actingAs($admin)->put("/osus/address-lookup/{$task->id}/columns", ['master_name' => '', 'master_address' => 'Other', 'subset_name' => ''])->assertRedirect();
        $this->assertSame('Other', $task->refresh()->payload['columns']['master_address']);

        $this->actingAs($admin)->put("/osus/address-lookup/{$task->id}/columns", ['master_name' => '', 'master_address' => 'Nope', 'subset_name' => ''])->assertSessionHasErrors('columns');
        $this->assertSame('Other', $task->refresh()->payload['columns']['master_address']);
    }

    public function test_someone_else_cannot_open_or_change_a_held_lookup(): void
    {
        $owner = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $task = $this->lookup($owner);

        $this->actingAs($other)->get("/osus/address-lookup/{$task->id}")->assertRedirect('/osus/address-lookup')->assertSessionHasErrors('task');
        $this->actingAs($other)->get("/osus/address-lookup/{$task->id}/download")->assertForbidden();
        $this->actingAs($other)->put("/osus/address-lookup/{$task->id}/columns", ['master_name' => 'x'])->assertForbidden();
        $this->actingAs($other)->delete("/osus/address-lookup/{$task->id}")->assertForbidden();
    }

    public function test_deleting_a_lookup_removes_both_files(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->lookup($admin);
        $paths = OsusTaskUpload::pluck('path');

        $this->actingAs($admin)->delete("/osus/address-lookup/{$task->id}")->assertRedirect('/osus/address-lookup');

        $this->assertSame(0, OsusTask::count());
        $this->assertSame(0, OsusTaskUpload::count());
        $paths->each(fn (string $path) => Storage::disk('local')->assertMissing($path));
    }
}

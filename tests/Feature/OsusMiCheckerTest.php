<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Models\User;
use App\Support\Osus\MiChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OsusMiCheckerTest extends TestCase
{
    use RefreshDatabase;

    private const CSV = "Last,MName,MI\nRamos,Santos Reyes,SR\nCruz,Santos,R\nLuna,,\nDiaz,,X\nSoto,Reyes,\nVega,Dela Cruz,dlc\n";

    private function upload(User $user, string $csv = self::CSV): OsusTask
    {
        Storage::fake('local');

        $this->actingAs($user)
            ->post('/osus/mi-checker', ['file' => UploadedFile::fake()->createWithContent('names.csv', $csv)])
            ->assertRedirect();

        return OsusTask::where('module', MiChecker::MODULE)->latest('id')->firstOrFail();
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function middleNames(): array
    {
        return [
            'one word' => ['Santos', ['S']],
            'two words' => ['Santos Reyes', ['S', 'R', 'SR']],
            'three words' => ['De La Pena', ['D', 'P', 'DLP']],
            'dela cruz' => ['dela cruz', ['D', 'C', 'DC', 'DLC']],
            'de la cruz' => ['DE  LA CRUZ', ['D', 'C', 'DC', 'DLC']],
            'same first and last' => ['Ana Bea Ana', ['A', 'ABA']],
            'blank' => ['  ', []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('middleNames')]
    public function test_the_accepted_initials_of_a_middle_name(string $mname, array $expected): void
    {
        $this->assertSame($expected, MiChecker::accepted($mname));
    }

    public function test_only_an_admin_can_open_the_tool(): void
    {
        $this->actingAs(User::factory()->create())->get('/osus/mi-checker')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/osus/mi-checker')->assertOk();
    }

    public function test_the_header_must_have_mname_and_mi(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/osus/mi-checker', ['file' => UploadedFile::fake()->createWithContent('a.csv', "Last,MI\nRamos,S\n")])->assertSessionHasErrors('file');
        $this->actingAs($admin)->post('/osus/mi-checker', ['file' => UploadedFile::fake()->createWithContent('b.csv', "Last,MName\nRamos,Santos\n")])->assertSessionHasErrors('file');

        $this->assertSame(0, OsusTask::count());
    }

    public function test_the_columns_are_found_ignoring_case_and_spaces(): void
    {
        $this->assertSame(['mname' => 1, 'mi' => 2], MiChecker::columns(['Last', ' mname ', 'Mi']));
    }

    public function test_the_page_lists_only_the_rows_that_break_the_rule(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->assertSame($admin->id, $task->permission_owner_id);
        Storage::disk('local')->assertExists(OsusTaskUpload::firstOrFail()->path);

        $this->actingAs($admin)->get("/osus/mi-checker/{$task->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('total_rows', 6)
                ->where('violation_count', 3)
                ->where('violations.data.0.number', 3)
                ->where('violations.data.0.accepted', ['S'])
                ->where('violations.data.1.number', 5)
                ->where('violations.data.2.number', 6));
    }

    public function test_saving_a_fix_removes_the_violation_and_is_logged(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/mi-checker/{$task->id}/cells", ['cells' => [
            ['row' => 1, 'column' => 2, 'value' => 'S'],
            ['row' => 3, 'column' => 2, 'value' => ''],
            ['row' => 4, 'column' => 2, 'value' => 'R'],
        ]])->assertRedirect();

        $this->actingAs($admin)->get("/osus/mi-checker/{$task->id}")->assertInertia(fn ($page) => $page->where('violation_count', 0));
        $this->assertTrue(AuditLog::where('action', 'osus.mi_checker.edited')->exists());
    }

    public function test_an_edit_outside_the_file_is_refused(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/mi-checker/{$task->id}/cells", ['cells' => [['row' => 99, 'column' => 0, 'value' => 'x']]])->assertSessionHasErrors('cells');
    }

    public function test_someone_else_cannot_open_or_change_a_held_file(): void
    {
        $owner = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $task = $this->upload($owner);

        $this->actingAs($other)->get("/osus/mi-checker/{$task->id}")->assertRedirect('/osus/mi-checker')->assertSessionHasErrors('task');
        $this->actingAs($other)->put("/osus/mi-checker/{$task->id}/cells", ['cells' => [['row' => 0, 'column' => 0, 'value' => 'x']]])->assertForbidden();
        $this->actingAs($other)->get("/osus/mi-checker/{$task->id}/download")->assertForbidden();
        $this->actingAs($other)->delete("/osus/mi-checker/{$task->id}")->assertForbidden();
    }

    public function test_the_file_downloads_and_the_task_deletes_with_its_file(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);
        $path = OsusTaskUpload::firstOrFail()->path;

        $response = $this->actingAs($admin)->get("/osus/mi-checker/{$task->id}/download")->assertOk();
        $this->assertStringContainsString('names_edited.xlsx', $response->headers->get('content-disposition'));

        $this->actingAs($admin)->delete("/osus/mi-checker/{$task->id}")->assertRedirect('/osus/mi-checker');
        $this->assertSame(0, OsusTask::count());
        Storage::disk('local')->assertMissing($path);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Models\User;
use App\Support\Osus\AnswerSheetValidator;
use App\Support\Osus\Grid;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OsusAnswerSheetValidatorTest extends TestCase
{
    use RefreshDatabase;

    /** Items = 4 digits across ADF+EDQ; AnsNo = 3 digits. Row 2 has 3 item digits, row 3 a 2-digit AnsNo. */
    private const CSV = "Name,ADF,EDQ,AnsNo\nAna,12,34,123\nBen,12,3,456\nCid,1-2,3 4,45\nDan,1,234,1234\n";

    /**
     * @param  array<string, mixed>  $extra
     */
    private function upload(User $user, array $extra = []): OsusTask
    {
        Storage::fake('local');

        $this->actingAs($user)->post('/osus/answer-sheet-validator', [
            'file' => UploadedFile::fake()->createWithContent('sheets.csv', self::CSV),
            'total_items' => 4,
            'ansno_digits' => 3,
            ...$extra,
        ])->assertRedirect();

        return OsusTask::where('module', AnswerSheetValidator::MODULE)->latest('id')->firstOrFail();
    }

    public function test_only_an_admin_can_open_the_tool(): void
    {
        $this->actingAs(User::factory()->create())->get('/osus/answer-sheet-validator')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/osus/answer-sheet-validator')->assertOk();
    }

    public function test_the_checks_count_digits_only(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->assertSame($admin->id, $task->permission_owner_id);
        Storage::disk('local')->assertExists(OsusTaskUpload::firstOrFail()->path);

        $this->actingAs($admin)->get("/osus/answer-sheet-validator/{$task->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.rows', 4)
                ->where('summary.adf_fail', 1)
                ->where('adf_failures.data.0.number', 3)
                ->where('adf_failures.data.0.digits', 3)
                ->where('summary.ansno_fail', 2)
                ->where('ansno_rows.data.0.number', 4)
                ->where('ansno_rows.data.1.number', 5));
    }

    public function test_a_limit_of_zero_turns_that_check_off(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin, ['total_items' => '', 'ansno_digits' => 0]);

        $this->actingAs($admin)->get("/osus/answer-sheet-validator/{$task->id}")
            ->assertInertia(fn ($page) => $page->where('summary.adf_fail', 0)->where('summary.ansno_fail', 0));
    }

    public function test_a_missing_column_is_named_in_the_error(): void
    {
        Storage::fake('local');

        $this->actingAs(User::factory()->admin()->create())
            ->post('/osus/answer-sheet-validator', ['file' => UploadedFile::fake()->createWithContent('a.csv', "Name,ADF,AnsNo\nAna,12,123\n")])
            ->assertSessionHasErrors(['file' => 'Column(s) not found in the file: EDQ. Give the right names under Column names.']);

        $this->assertSame(0, OsusTask::count());
    }

    public function test_other_column_names_can_be_given(): void
    {
        $admin = User::factory()->admin()->create();
        Storage::fake('local');

        $this->actingAs($admin)->post('/osus/answer-sheet-validator', [
            'file' => UploadedFile::fake()->createWithContent('a.csv', "n,front,back,no\nAna,12,34,123\n"),
            'col_adf' => 'front', 'col_edq' => 'BACK', 'col_ansno' => 'no',
        ])->assertRedirect();

        $this->assertSame(1, OsusTask::count());
    }

    public function test_an_edit_is_counted_and_taking_it_back_removes_it(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/answer-sheet-validator/{$task->id}/edits", ['edits' => [['row' => 2, 'value' => '789'], ['row' => 3, 'value' => '']]])->assertRedirect();

        $this->assertSame([2 => '789'], $task->refresh()->payload['edits']);
        $this->actingAs($admin)->get("/osus/answer-sheet-validator/{$task->id}")
            ->assertInertia(fn ($page) => $page->where('summary.ansno_fail', 1)->where('summary.edited', 1));

        $this->actingAs($admin)->put("/osus/answer-sheet-validator/{$task->id}/edits", ['edits' => [['row' => 2, 'value' => '45']]])->assertRedirect();
        $this->assertSame([], $task->refresh()->payload['edits']);
        $this->assertTrue(AuditLog::where('action', 'osus.answer_sheet_validator.edited')->exists());
    }

    public function test_an_edit_outside_the_file_is_refused(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/answer-sheet-validator/{$task->id}/edits", ['edits' => [['row' => 99, 'value' => '123']]])->assertSessionHasErrors('edits');
    }

    public function test_changing_the_limits_runs_the_checks_again(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);

        $this->actingAs($admin)->put("/osus/answer-sheet-validator/{$task->id}/settings", ['total_items' => 0, 'ansno_digits' => 0])->assertRedirect();

        $this->actingAs($admin)->get("/osus/answer-sheet-validator/{$task->id}")
            ->assertInertia(fn ($page) => $page->where('summary.adf_fail', 0)->where('summary.ansno_fail', 0));
    }

    public function test_the_audit_download_keeps_the_original_and_the_processed_one_replaces_it(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);
        $this->actingAs($admin)->put("/osus/answer-sheet-validator/{$task->id}/edits", ['edits' => [['row' => 2, 'value' => '789']]]);

        $audit = $this->actingAs($admin)->get("/osus/answer-sheet-validator/{$task->id}/download/audit")->assertOk();
        $rows = Grid::read($audit->baseResponse->getFile()->getPathname(), 'a.xlsx')['rows'];
        $this->assertSame(['Name', 'ADF', 'EDQ', 'AnsNo', 'AnsNo_Edited'], $rows[0]);
        $this->assertSame(['Cid', '1-2', '3 4', '45', '789'], $rows[3]);

        $processed = $this->actingAs($admin)->get("/osus/answer-sheet-validator/{$task->id}/download/processed")->assertOk();
        $rows = Grid::read($processed->baseResponse->getFile()->getPathname(), 'p.xlsx')['rows'];
        $this->assertSame(['Name', 'ADF', 'EDQ', 'AnsNo'], $rows[0]);
        $this->assertSame(['Cid', '1-2', '3 4', '789'], $rows[3]);

        $this->actingAs($admin)->get("/osus/answer-sheet-validator/{$task->id}/download/other")->assertNotFound();
    }

    public function test_someone_else_cannot_open_or_change_a_held_file(): void
    {
        $owner = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $task = $this->upload($owner);

        $this->actingAs($other)->get("/osus/answer-sheet-validator/{$task->id}")->assertRedirect('/osus/answer-sheet-validator')->assertSessionHasErrors('task');
        $this->actingAs($other)->put("/osus/answer-sheet-validator/{$task->id}/edits", ['edits' => [['row' => 0, 'value' => '1']]])->assertForbidden();
        $this->actingAs($other)->put("/osus/answer-sheet-validator/{$task->id}/settings", ['total_items' => 1, 'ansno_digits' => 1])->assertForbidden();
        $this->actingAs($other)->get("/osus/answer-sheet-validator/{$task->id}/download/audit")->assertForbidden();
        $this->actingAs($other)->delete("/osus/answer-sheet-validator/{$task->id}")->assertForbidden();
    }

    public function test_deleting_a_task_removes_its_file(): void
    {
        $admin = User::factory()->admin()->create();
        $task = $this->upload($admin);
        $path = OsusTaskUpload::firstOrFail()->path;

        $this->actingAs($admin)->delete("/osus/answer-sheet-validator/{$task->id}")->assertRedirect('/osus/answer-sheet-validator');

        $this->assertSame(0, OsusTask::count());
        Storage::disk('local')->assertMissing($path);
    }
}

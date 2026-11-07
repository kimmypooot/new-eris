<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\HgeApplication;
use App\Models\HgeBulkReviewItem;
use App\Models\HgeGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\Backups;
use App\Support\Hge\Bulk\BulkParser;
use App\Support\Hge\SpreadsheetReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HgeToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
        Cache::flush();
        $this->admin = User::factory()->admin()->create();
    }

    private function graduate(string $name, int $year = 2020, ?string $date = null): HgeGraduate
    {
        return HgeGraduate::factory()->create(['graduate_name' => $name, 'graduation_year' => $year, 'graduation_date' => $date]);
    }

    private function csv(string ...$lines): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bulk').'.csv';
        file_put_contents($path, implode("\n", ['CoEIssueDate,LName,FName,MI,MName,ExtName', ...$lines])."\n");

        return new UploadedFile($path, 'applicants.csv', null, null, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(UploadedFile $file, ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin)->postJson('/hge/tools/bulk/preview', ['file' => $file])->assertOk()->json();
    }

    public function test_the_tools_page_shows_the_waiting_count_backups_and_limits(): void
    {
        HgeBulkReviewItem::create(['person_key' => str_repeat('a', 40), 'last_name' => 'A', 'first_name' => 'B', 'application_date' => '2024-01-01', 'reason' => 'loose', 'candidate_ids' => [1], 'status' => 'pending']);

        $this->actingAs($this->admin)->get('/hge/tools')
            ->assertInertia(fn ($page) => $page->component('Hge/Tools/Index')->where('pending', 1)->where('limits', ['megabytes' => 10, 'rows' => 50000])->has('backups', 0));
    }

    public function test_the_template_downloads_and_its_header_row_is_found_by_the_parser(): void
    {
        $response = $this->actingAs($this->admin)->get('/hge/tools/bulk/template')->assertOk()->assertDownload('HGE_Bulk_Update_Template.xlsx');
        $copy = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($copy, file_get_contents($response->baseResponse->getFile()->getPathname()));

        $read = SpreadsheetReader::readFile($copy, 'template.xlsx');
        @unlink($copy);

        $this->assertSame('CoEIssueDate', $read['rows'][6][1]);
        $parsed = BulkParser::parse($read['rows']);
        $this->assertTrue($parsed['ok']);
        $this->assertSame([], $parsed['people']);
    }

    public function test_a_preview_counts_everything_and_writes_nothing(): void
    {
        $this->graduate('SANDAGAN, NILVEN A.');
        $this->graduate('REYES, ANA');

        $json = $this->preview($this->csv('4/2/2024,SANDAGAN,NILVEN,A.,AROZADO,', '4/3/2024,REYES,ANA,B,BAUTISTA,', '4/4/2024,NOBODY,HERE,,,', 'garbage,BAD,DATE,,,'));

        $this->assertSame('success', $json['status']);
        $this->assertSame(['people' => 3, 'to_file' => 1, 'already_approved' => 0, 'review' => 1, 'not_found' => 1, 'invalid' => 1, 'invalid_date' => 0, 'handled' => 0], $json['counts']);
        $this->assertSame([['row' => 5, 'message' => 'The date applied is not a valid date.', 'name' => 'BAD, DATE']], $json['invalid']);
        $this->assertSame(4, $json['rows_read']);
        $this->assertSame('applicants.csv', $json['filename']);
        $this->assertSame(0, HgeApplication::count());
        $this->assertSame(0, HgeBulkReviewItem::count());
    }

    public function test_the_real_legacy_xls_export_is_previewed_through_the_whole_pipeline(): void
    {
        $this->graduate('SANDAGAN, NILVEN A.');
        $file = new UploadedFile(__DIR__.'/../fixtures/hge/xls-reader-sample.xls', 'export.xls', null, null, true);

        $json = $this->preview($file);

        $this->assertSame(3, $json['counts']['people']);
        $this->assertSame(1, $json['counts']['to_file']);
    }

    public function test_confirming_files_the_applications_saves_the_review_and_cannot_be_repeated(): void
    {
        $sure = $this->graduate('SANDAGAN, NILVEN A.');
        $this->graduate('REYES, ANA');
        $json = $this->preview($this->csv('4/2/2024,SANDAGAN,NILVEN,A.,AROZADO,', '4/3/2024,REYES,ANA,B,BAUTISTA,'));

        $this->actingAs($this->admin)->postJson('/hge/tools/bulk/apply', ['token' => $json['token']])
            ->assertOk()->assertJsonPath('filed', 1)->assertJsonPath('review_added', 1)->assertJsonPath('message', '1 application(s) filed, 0 approved.');

        $application = $sure->application()->first();
        $this->assertSame(['2024-04-02', '2024-04-02'], [$application->application_date->toDateString(), $application->approved_at->toDateString()]);
        $this->assertSame(1, HgeBulkReviewItem::where('status', 'pending')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.application.bulk_filed', 'user_id' => $this->admin->id]);

        $this->actingAs($this->admin)->postJson('/hge/tools/bulk/apply', ['token' => $json['token']])->assertStatus(422);
        $this->assertSame(1, HgeApplication::count());
    }

    public function test_a_preview_belongs_to_whoever_made_it_and_a_bad_token_does_nothing(): void
    {
        $this->graduate('SANDAGAN, NILVEN A.');
        $json = $this->preview($this->csv('4/2/2024,SANDAGAN,NILVEN,A.,AROZADO,'));
        $other = User::factory()->admin()->create();

        $this->actingAs($other)->postJson('/hge/tools/bulk/apply', ['token' => $json['token']])->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/hge/tools/bulk/apply', ['token' => 'not-a-token'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/hge/tools/bulk/apply', [])->assertStatus(422);
        $this->assertSame(0, HgeApplication::count());

        // The other admin's attempt did not use it up.
        $this->actingAs($this->admin)->postJson('/hge/tools/bulk/apply', ['token' => $json['token']])->assertOk()->assertJsonPath('filed', 1);
    }

    public function test_an_expired_preview_cannot_be_confirmed(): void
    {
        $this->graduate('SANDAGAN, NILVEN A.');
        $json = $this->preview($this->csv('4/2/2024,SANDAGAN,NILVEN,A.,AROZADO,'));
        Cache::forget("hge:bulk:{$json['token']}");

        $this->actingAs($this->admin)->postJson('/hge/tools/bulk/apply', ['token' => $json['token']])->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'expired'));
    }

    public function test_the_review_file_lists_what_could_not_be_filed_and_is_the_askers_own(): void
    {
        $this->graduate('REYES, ANA');
        $json = $this->preview($this->csv('4/3/2024,REYES,ANA,B,BAUTISTA,', 'garbage,BAD,DATE,,,'));

        $response = $this->actingAs($this->admin)->get('/hge/tools/bulk/report?token='.$json['token'])->assertOk()->assertDownload('HGE_BULK_UPDATE_REVIEW.xlsx');
        $copy = tempnam(sys_get_temp_dir(), 'rep').'.xlsx';
        file_put_contents($copy, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $grid = SpreadsheetReader::readXlsx($copy);
        @unlink($copy);

        $this->assertSame(['REYES', 'ANA'], [$grid[4][3], $grid[4][4]]);
        $this->assertStringContainsString('Loose match', $grid[4][8]);
        $this->assertSame('REYES, ANA', $grid[4][9]);
        $this->assertStringContainsString('Row not read: The date applied is not a valid date.', $grid[5][8]);

        $this->actingAs(User::factory()->admin()->create())->get('/hge/tools/bulk/report?token='.$json['token'])->assertNotFound();
        $this->actingAs($this->admin)->get('/hge/tools/bulk/report?token=nope')->assertNotFound();
    }

    public function test_a_bad_sheet_is_refused_with_a_reason(): void
    {
        $noHeader = tempnam(sys_get_temp_dir(), 'bulk').'.csv';
        file_put_contents($noHeader, "Name,Date\nx,y\n");
        $headerOnly = tempnam(sys_get_temp_dir(), 'bulk').'.csv';
        file_put_contents($headerOnly, "CoEIssueDate,LName,FName\n");
        $disguised = UploadedFile::fake()->createWithContent('list.xlsx', 'not a workbook');

        $post = fn ($file) => $this->actingAs($this->admin)->postJson('/hge/tools/bulk/preview', ['file' => $file]);

        $post(new UploadedFile($noHeader, 'a.csv', null, null, true))->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'header row'));
        $post(new UploadedFile($headerOnly, 'a.csv', null, null, true))->assertStatus(422)->assertJsonPath('message', 'The file has no data rows below the header.');
        $post($disguised)->assertStatus(422)->assertJsonPath('message', 'The file is not a valid Excel (.xlsx) file.');
        $post(UploadedFile::fake()->create('a.pdf', 10))->assertStatus(422)->assertJsonValidationErrors('file');
        $this->actingAs($this->admin)->postJson('/hge/tools/bulk/preview', [])->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_the_review_list_and_resolving_an_item_over_http(): void
    {
        $candidate = $this->graduate('REYES, ANA');
        $json = $this->preview($this->csv('4/3/2024,REYES,ANA,B,BAUTISTA,'));
        $this->actingAs($this->admin)->postJson('/hge/tools/bulk/apply', ['token' => $json['token']])->assertOk();
        $item = HgeBulkReviewItem::firstOrFail();

        $this->actingAs($this->admin)->getJson('/hge/tools/bulk/review')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.name', 'REYES, ANA BAUTISTA')->assertJsonPath('items.0.candidates.0.id', $candidate->id);

        $this->actingAs($this->admin)->postJson("/hge/tools/bulk/review/{$item->id}", ['action' => 'nonsense'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/hge/tools/bulk/review/{$item->id}", ['action' => 'file'])->assertStatus(422)->assertJsonValidationErrors('graduate_id');
        $this->actingAs($this->admin)->postJson("/hge/tools/bulk/review/{$item->id}", ['action' => 'file', 'graduate_id' => $candidate->id])
            ->assertOk()->assertJsonPath('message', 'Application filed.')->assertJsonPath('pending', 0);

        $this->assertNotNull($candidate->application()->first());
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.application.bulk_resolved']);
        $this->actingAs($this->admin)->postJson("/hge/tools/bulk/review/{$item->id}", ['action' => 'dismiss'])->assertStatus(422)->assertJsonPath('message', 'This item was already resolved.');
    }

    public function test_only_an_administrator_uses_the_tools(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);

        $this->actingAs($user)->get('/hge/tools')->assertForbidden();
        $this->actingAs($user)->postJson('/hge/tools/bulk/preview', ['file' => $this->csv('4/2/2024,A,B,,,')])->assertForbidden();
        $this->actingAs($user)->postJson('/hge/tools/bulk/apply', ['token' => str_repeat('a', 32)])->assertForbidden();
        $this->actingAs($user)->get('/hge/tools/bulk/template')->assertForbidden();
        $this->actingAs($user)->getJson('/hge/tools/bulk/review')->assertForbidden();
        $this->actingAs($user)->post('/hge/tools/backups')->assertForbidden();
    }

    // ----------------------------------------------------------------- backups

    public function test_a_backup_is_a_zip_with_a_csv_per_table_listed_downloadable_and_deletable(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => '']);
        $upload = HgeUpload::factory()->create(['school_id' => $school->id]);
        HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $school->id, 'graduate_name' => 'PEÑA, "JOSE", A.']);

        $this->actingAs($this->admin)->post('/hge/tools/backups')->assertSessionHas('status');

        $name = app(Backups::class)->all()[0]['name'];
        $this->assertMatchesRegularExpression('/^hge-backup-\d{8}-\d{6}\.zip$/', $name);

        $zip = new \ZipArchive;
        $zip->open(Storage::disk('hge')->path("backups/{$name}"));
        $this->assertSame(count(Backups::TABLES), $zip->numFiles);
        $graduates = $zip->getFromName('hge_graduates.csv');
        $this->assertStringContainsString('graduate_name', $graduates);
        $this->assertStringContainsString('"PEÑA, ""JOSE"", A."', $graduates);
        $this->assertStringContainsString('SAMPLE UNIVERSITY', $zip->getFromName('hge_schools.csv'));
        $zip->close();

        $this->actingAs($this->admin)->get("/hge/tools/backups/{$name}")->assertOk()->assertDownload($name);
        $this->actingAs($this->admin)->get('/hge/tools')->assertInertia(fn ($page) => $page->has('backups', 1)->where('backups.0.name', $name));

        $this->actingAs($this->admin)->delete("/hge/tools/backups/{$name}")->assertSessionHas('status', 'Backup deleted.');
        $this->assertSame([], app(Backups::class)->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.backup.created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.backup.downloaded']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.backup.deleted']);
    }

    public function test_only_backups_the_app_wrote_can_be_reached(): void
    {
        Storage::disk('hge')->put('backups/secret.zip', 'x');
        Storage::disk('hge')->put('pdfs/hge-backup-20260101-000000.zip', 'x');

        $this->actingAs($this->admin)->get('/hge/tools/backups/secret.zip')->assertNotFound();
        $this->actingAs($this->admin)->get('/hge/tools/backups/hge-backup-20260101-000000.zip')->assertNotFound();
        $this->actingAs($this->admin)->delete('/hge/tools/backups/..%2F..%2F.env')->assertNotFound();
        Storage::disk('hge')->assertExists('backups/secret.zip');
    }

    // ------------------------------------------------- bulk graduation date

    public function test_the_years_of_a_school_are_listed_for_the_dialog_to_an_administrator_only(): void
    {
        $record = $this->graduate('A, A', 2024);
        $this->graduate('B, B', 2022);

        $this->actingAs($this->admin)->getJson("/hge/lookup/school-years?school_id={$record->school_id}")->assertOk()->assertJsonPath('years', [2024]);
        $this->actingAs(User::factory()->create(['role' => UserRole::User]))->getJson("/hge/lookup/school-years?school_id={$record->school_id}")->assertForbidden();
    }

    public function test_a_missing_date_is_filled_in_for_a_whole_school_and_year_but_only_within_that_year(): void
    {
        $one = $this->graduate('A, A', 2025);
        $two = HgeGraduate::factory()->create(['upload_id' => $one->upload_id, 'school_id' => $one->school_id, 'graduation_year' => 2025, 'graduation_date' => null]);
        $otherYear = HgeGraduate::factory()->create(['upload_id' => $one->upload_id, 'school_id' => $one->school_id, 'graduation_year' => 2024, 'graduation_date' => null]);
        $elsewhere = $this->graduate('C, C', 2025);

        $this->actingAs($this->admin)->post('/hge/lookup/bulk-date', ['school_id' => $one->school_id, 'year' => 2025, 'graduation_date' => '2024-05-30'])
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'must be in 2025'));
        $this->assertNull($two->fresh()->graduation_date);

        $this->actingAs($this->admin)->post('/hge/lookup/bulk-date', ['school_id' => $one->school_id, 'year' => 2025, 'graduation_date' => '2025-05-30'])->assertSessionHas('status', '2 record(s) updated.');

        $this->assertSame('2025-05-30', $one->fresh()->graduation_date->toDateString());
        $this->assertSame('2025-05-30', $two->fresh()->graduation_date->toDateString());
        $this->assertNull($otherYear->fresh()->graduation_date);
        $this->assertNotSame('2025-05-30', $elsewhere->fresh()->graduation_date?->toDateString());
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.record.updated']);
    }

    public function test_the_bulk_date_needs_records_a_real_date_and_an_administrator(): void
    {
        $school = HgeSchool::factory()->create();

        $this->actingAs($this->admin)->post('/hge/lookup/bulk-date', ['school_id' => $school->id, 'year' => 2025, 'graduation_date' => '2025-05-30'])->assertSessionHas('error', 'No honor graduate records were found for this school and year.');
        $this->actingAs($this->admin)->post('/hge/lookup/bulk-date', ['school_id' => $school->id, 'year' => 2025, 'graduation_date' => '2025-02-31'])->assertSessionHasErrors('graduation_date');
        $this->actingAs($this->admin)->post('/hge/lookup/bulk-date', ['year' => 2025, 'graduation_date' => '2025-05-30'])->assertSessionHasErrors('school_id');
        $this->actingAs(User::factory()->create(['role' => UserRole::User]))->post('/hge/lookup/bulk-date', ['school_id' => $school->id, 'year' => 2025, 'graduation_date' => '2025-05-30'])->assertForbidden();
    }
}

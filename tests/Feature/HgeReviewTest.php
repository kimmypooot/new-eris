<?php

namespace Tests\Feature;

use App\Enums\GraduateSource;
use App\Enums\UploadStatus;
use App\Enums\UserRole;
use App\Models\HgeApplication;
use App\Models\HgeDraft;
use App\Models\HgeDuplicateFinding;
use App\Models\HgeGraduate;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class HgeReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $name, array $extra = []): array
    {
        return ['graduate_name' => $name, 'course' => 'BSIT', 'latin_honor' => 'CUM LAUDE', 'graduation_date' => '2025-05-30', 'graduation_year' => 2025, 'source' => 'ai', ...$extra];
    }

    private function upload(UploadStatus $status = UploadStatus::Extracted): HgeUpload
    {
        return HgeUpload::factory()->create(['school_year' => '2025', 'extraction_status' => $status, 'records_extracted' => 0]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $removals
     */
    private function save(HgeUpload $upload, array $rows, array $removals = [])
    {
        return $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/save", ['rows' => $rows, 'removals' => $removals]);
    }

    public function test_the_review_opens_on_the_draft_with_its_removal_reasons(): void
    {
        $upload = $this->upload(UploadStatus::Draft);
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => [$this->row('DELA CRUZ, JUAN')], 'removals' => [['id' => null, 'name' => 'GONE, ONE', 'reason' => 'Signature page']]]);

        $this->actingAs($this->admin)->get("/hge/review/{$upload->id}")
            ->assertInertia(fn ($page) => $page
                ->component('Hge/Review/Index')
                ->where('source', 'draft')
                ->where('rows.0.graduate_name', 'DELA CRUZ, JUAN')
                ->where('removals.0.reason', 'Signature page')
                ->where('upload.file_url', fn ($url) => str_ends_with($url, "/hge/uploads/{$upload->id}/file")));
    }

    public function test_a_saved_upload_is_reviewed_from_its_records_and_a_pending_one_starts_empty(): void
    {
        $saved = $this->upload(UploadStatus::Reviewed);
        HgeGraduate::factory()->create(['upload_id' => $saved->id, 'school_id' => $saved->school_id, 'graduate_name' => 'B, B']);
        HgeGraduate::factory()->create(['upload_id' => $saved->id, 'school_id' => $saved->school_id, 'graduate_name' => 'A, A']);

        $this->actingAs($this->admin)->get("/hge/review/{$saved->id}")
            ->assertInertia(fn ($page) => $page->where('source', 'saved')->has('rows', 2)->where('rows.0.graduate_name', 'A, A')->has('rows.0.id'));

        $this->actingAs($this->admin)->get('/hge/review/'.$this->upload(UploadStatus::Failed)->id)
            ->assertInertia(fn ($page) => $page->where('source', null)->has('rows', 0));
    }

    public function test_a_review_cannot_start_until_every_page_has_been_read(): void
    {
        $upload = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Draft, 'total_pages' => 6, 'extracted_through_page' => 2]);

        $this->actingAs($this->admin)->get("/hge/review/{$upload->id}")->assertRedirect("/hge/uploads/{$upload->id}");
    }

    public function test_rows_matching_a_record_saved_elsewhere_carry_a_duplicate_badge(): void
    {
        $other = HgeGraduate::factory()->create(['graduate_name' => 'DELA CRUZ, JUAN', 'course' => 'BSIT']);
        $upload = $this->upload();
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => [$this->row('Dela Cruz Juan'), $this->row('SANTOS, MARIA')]]);
        HgeApplication::factory()->create(['graduate_id' => $other->id]);

        $this->actingAs($this->admin)->get("/hge/review/{$upload->id}")
            ->assertInertia(fn ($page) => $page
                ->where('rows.0.duplicate.has_applied', true)
                ->where('rows.0.duplicate.exact', true)
                ->where('rows.1.duplicate', null));
    }

    public function test_the_first_save_adds_the_records_clears_the_draft_and_marks_the_upload_reviewed(): void
    {
        $upload = $this->upload();
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => [$this->row('A, A')]]);

        $this->save($upload, [$this->row('A, A'), $this->row('B, B', ['graduation_date' => null, 'graduation_year' => 2024, 'source' => 'template'])])
            ->assertOk()
            ->assertJsonPath('message', '2 record(s) saved.')
            ->assertJsonPath('redirect', url("/hge/uploads/{$upload->id}"));

        $this->assertSame(['A, A', 'B, B'], HgeGraduate::where('upload_id', $upload->id)->orderBy('id')->pluck('graduate_name')->all());
        $saved = HgeGraduate::where('graduate_name', 'B, B')->first();
        $this->assertSame($upload->school_id, $saved->school_id);
        $this->assertSame(2024, $saved->graduation_year);
        $this->assertSame(GraduateSource::Template, $saved->source);
        $upload->refresh();
        $this->assertSame(UploadStatus::Reviewed, $upload->extraction_status);
        $this->assertSame(2, $upload->records_extracted);
        $this->assertSame(0, HgeDraft::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.records.saved', 'subject_id' => $upload->id]);
    }

    public function test_an_incomplete_row_stops_the_save_and_is_named_by_number(): void
    {
        $upload = $this->upload();

        $this->save($upload, [$this->row('A, A'), $this->row('', ['latin_honor' => 'HONORABLE'])])
            ->assertStatus(422)->assertJsonPath('message', 'Record(s) 2 are incomplete. Please fix them before saving.');

        $this->assertSame(0, HgeGraduate::count());
        $this->save($upload, [])->assertStatus(422)->assertJsonPath('message', 'There are no records to save.');
    }

    public function test_the_year_follows_the_date_and_unknown_fields_are_ignored(): void
    {
        $upload = $this->upload();

        $this->save($upload, [$this->row('A, A', ['graduation_year' => 1999, 'school_id' => 999, 'upload_id' => 999, 'source' => 'hacked'])])->assertOk();

        $graduate = HgeGraduate::firstOrFail();
        $this->assertSame(2025, $graduate->graduation_year);
        $this->assertSame($upload->id, $graduate->upload_id);
        $this->assertSame($upload->school_id, $graduate->school_id);
        $this->assertNull($graduate->source);
    }

    public function test_a_later_save_updates_by_id_adds_new_rows_and_bins_the_removed_with_their_reason(): void
    {
        $upload = $this->upload(UploadStatus::Reviewed);
        $keep = HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $upload->school_id, 'graduate_name' => 'KEEP, ONE']);
        $drop = HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $upload->school_id, 'graduate_name' => 'DROP, ONE']);

        $this->save($upload, [$this->row('KEEP, CORRECTED', ['id' => $keep->id, 'source' => 'manual']), $this->row('NEW, ONE')], [['id' => $drop->id, 'name' => 'DROP, ONE', 'reason' => 'Listed twice by mistake']])
            ->assertOk()->assertJsonPath('removed_count', 1);

        $this->assertSame('KEEP, CORRECTED', $keep->fresh()->graduate_name);
        $this->assertSame(GraduateSource::Manual, $keep->fresh()->source);
        $this->assertDatabaseMissing('hge_graduates', ['id' => $drop->id]);
        $this->assertDatabaseHas('hge_graduates', ['graduate_name' => 'NEW, ONE']);

        $binned = HgeRecycledGraduate::firstOrFail();
        $this->assertSame($drop->id, $binned->original_id);
        $this->assertSame('Listed twice by mistake', $binned->deleted_reason);
        $this->assertSame('review_edit', $binned->deleted_via);
        $this->assertSame($this->admin->id, $binned->deleted_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.records.removed']);
    }

    public function test_a_record_with_a_filed_application_cannot_be_dropped_and_nothing_changes(): void
    {
        $upload = $this->upload(UploadStatus::Reviewed);
        $applied = HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $upload->school_id, 'graduate_name' => 'APPLIED, ONE']);
        $other = HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $upload->school_id, 'graduate_name' => 'OTHER, ONE']);
        HgeApplication::factory()->create(['graduate_id' => $applied->id]);

        $this->save($upload, [$this->row('OTHER, EDITED', ['id' => $other->id]), $this->row('BRAND, NEW')])
            ->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'APPLIED, ONE'));

        $this->assertSame('OTHER, ONE', $other->fresh()->graduate_name);
        $this->assertDatabaseMissing('hge_graduates', ['graduate_name' => 'BRAND, NEW']);
        $this->assertSame(0, HgeRecycledGraduate::count());
    }

    public function test_a_locked_record_is_kept_exactly_as_saved_whatever_the_browser_sends(): void
    {
        $upload = $this->upload(UploadStatus::Draft);
        $applied = HgeGraduate::factory()->create(['upload_id' => $upload->id, 'school_id' => $upload->school_id, 'graduate_name' => 'APPLIED, ONE', 'course' => 'BSN']);
        HgeApplication::factory()->create(['graduate_id' => $applied->id]);

        $this->save($upload, [$this->row('TAMPERED, NAME', ['id' => $applied->id, 'locked' => true, 'applied_on' => '2026-01-01'])])->assertOk();

        $this->assertSame(['APPLIED, ONE', 'BSN'], [$applied->fresh()->graduate_name, $applied->fresh()->course]);
    }

    public function test_an_id_from_another_upload_is_never_updated(): void
    {
        $upload = $this->upload();
        $foreign = HgeGraduate::factory()->create(['graduate_name' => 'FOREIGN, ONE']);

        $this->save($upload, [$this->row('INTRUDER, ONE', ['id' => $foreign->id])])->assertOk();

        $this->assertSame('FOREIGN, ONE', $foreign->fresh()->graduate_name);
        $this->assertDatabaseHas('hge_graduates', ['graduate_name' => 'INTRUDER, ONE', 'upload_id' => $upload->id]);
    }

    public function test_saving_as_a_draft_keeps_the_rows_apart_from_the_records(): void
    {
        $upload = $this->upload(UploadStatus::Extracted);

        $this->actingAs($this->admin)->putJson("/hge/review/{$upload->id}/draft", [
            'rows' => [$this->row('A, A'), $this->row('', ['latin_honor' => 'bad'])],
            'removals' => [['id' => null, 'name' => 'GONE, ONE', 'reason' => 'Signature page']],
        ])->assertOk();

        $this->assertSame(0, HgeGraduate::count());
        $draft = HgeDraft::firstOrFail();
        $this->assertCount(2, $draft->rows);
        $this->assertSame('Signature page', $draft->removals[0]['reason']);
        $this->assertSame(UploadStatus::Draft, $upload->refresh()->extraction_status);
    }

    public function test_the_duplicate_prompt_lists_names_twice_in_the_review_and_names_saved_elsewhere(): void
    {
        $upload = $this->upload();
        HgeGraduate::factory()->create(['graduate_name' => 'SAVED, ELSEWHERE']);

        $groups = $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/duplicates", ['rows' => [
            $this->row('TWICE, HERE'), $this->row('Twice Here'), $this->row('saved elsewhere'), $this->row('UNIQUE, ONE'),
        ]])->assertOk()->json('groups');

        $this->assertCount(2, $groups);
        $this->assertCount(2, $groups[0]['staged']);
        $this->assertSame([], $groups[0]['saved']);
        $this->assertCount(1, $groups[1]['saved']);
    }

    public function test_confirming_duplicates_keeps_a_finding_against_the_first_saved_original(): void
    {
        $upload = $this->upload();
        $upload->school->update(['school_name' => 'REVIEW COLLEGE', 'campus' => '']);
        $first = HgeGraduate::factory()->create(['graduate_name' => 'DELA CRUZ, JUAN']);
        HgeGraduate::factory()->create(['graduate_name' => 'Dela Cruz Juan']);

        $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/confirm-duplicates", [
            'reason' => 'Already on the Leyte list',
            'rows' => [$this->row('DELA CRUZ JUAN'), $this->row('NOT SAVED ANYWHERE')],
        ])->assertOk()->assertJsonPath('tagged', 1)->assertJsonPath('untagged', 1)->assertJsonPath('originals', 1);

        $finding = HgeDuplicateFinding::firstOrFail();
        $this->assertSame($first->id, $finding->original_graduate_id);
        $this->assertSame('REVIEW COLLEGE', $finding->school);
        $this->assertSame($upload->original_filename, $finding->source_filename);
        $this->assertSame($this->admin->id, $finding->confirmed_by);

        $this->actingAs($this->admin)->getJson("/hge/lookup/{$first->id}/duplicates")
            ->assertOk()->assertJsonPath('name', 'DELA CRUZ, JUAN')->assertJsonCount(1, 'findings')->assertJsonPath('findings.0.school', 'REVIEW COLLEGE');
        $this->actingAs($this->admin)->getJson('/hge/lookup/'.HgeGraduate::factory()->create()->id.'/duplicates')->assertNotFound();
    }

    public function test_confirming_duplicates_needs_a_proper_reason_and_never_touches_locked_rows(): void
    {
        $upload = $this->upload();

        $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/confirm-duplicates", ['reason' => 'N/A', 'rows' => [$this->row('A, A')]])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/confirm-duplicates", ['reason' => 'Looked at it', 'rows' => [$this->row('A, A', ['locked' => true])]])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/confirm-duplicates", ['reason' => 'Looked at it', 'rows' => []])->assertStatus(422);

        $this->assertSame(0, HgeDuplicateFinding::count());
    }

    public function test_graduates_of_a_review_row_list_import_from_xlsx_with_alias_headers_and_report_what_was_skipped(): void
    {
        $upload = $this->upload();
        $path = tempnam(sys_get_temp_dir(), 'hge').'.xlsx';
        $writer = new \OpenSpout\Writer\XLSX\Writer;
        $writer->openToFile($path);
        foreach ([['Some title row'], ['Graduate Name', 'Degree', 'Honor', 'Date'], ['Dela Cruz, Juan', 'BSIT', 'cum  laude', '24/07/2025'], ['Santos, Maria', 'BSN', 'Magna Cum Laude', 'not a date'], ['', 'BSA', 'cum laude', ''], ['Reyes, Ana', 'BSED', 'distinction', ''], [' ', ' ', ' ', ' ']] as $r) {
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($r));
        }
        $writer->close();

        $response = $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/import", ['file' => new UploadedFile($path, 'rows.xlsx', null, null, true)])->assertOk();

        $response->assertJsonPath('rows.0.graduate_name', 'Dela Cruz, Juan')
            ->assertJsonPath('rows.0.latin_honor', 'CUM LAUDE')
            ->assertJsonPath('rows.0.graduation_date', '2025-07-24')
            ->assertJsonPath('rows.0.source', 'manual')
            ->assertJsonPath('rows.1.graduation_date', null)
            ->assertJsonPath('rows.1.graduation_year', 2025)
            ->assertJsonPath('undated', 1);
        $this->assertCount(2, $response->json('rows'));
        $this->assertSame([['row' => 5, 'reason' => 'The name is missing.'], ['row' => 6, 'reason' => 'The honor received is not Cum Laude, Magna Cum Laude or Summa Cum Laude.']], $response->json('skipped'));
        $this->assertSame(0, HgeGraduate::count());
    }

    public function test_graduates_import_from_a_semicolon_csv_in_windows_1252(): void
    {
        $upload = $this->upload();
        $csv = mb_convert_encoding("Name of Honor Graduate;Course;Honors Received;Date of Graduation\nPEÑA, JOSE;BSIT;CUM LAUDE;2025-06-01\n", 'Windows-1252', 'UTF-8');
        $path = tempnam(sys_get_temp_dir(), 'hge').'.csv';
        file_put_contents($path, $csv);

        $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/import", ['file' => new UploadedFile($path, 'rows.csv', null, null, true)])
            ->assertOk()->assertJsonPath('rows.0.graduate_name', 'PEÑA, JOSE')->assertJsonPath('rows.0.graduation_date', '2025-06-01');
    }

    public function test_an_import_without_a_header_or_that_is_not_a_spreadsheet_is_refused(): void
    {
        $upload = $this->upload();
        $csv = tempnam(sys_get_temp_dir(), 'hge').'.csv';
        file_put_contents($csv, "just,some,numbers\n1,2,3\n");
        $fake = UploadedFile::fake()->createWithContent('rows.xlsx', 'not a workbook');

        $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/import", ['file' => new UploadedFile($csv, 'rows.csv', null, null, true)])
            ->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'The header row was not found'));
        $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/import", ['file' => $fake])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/hge/review/{$upload->id}/import", ['file' => UploadedFile::fake()->create('rows.pdf', 10)])->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_the_import_template_is_a_header_only_workbook(): void
    {
        $response = $this->actingAs($this->admin)->get('/hge/review/template')->assertOk()->assertDownload('Latin_Honor_Review_Import_Template.xlsx');
        $copy = tempnam(sys_get_temp_dir(), 'hge').'.xlsx';
        file_put_contents($copy, file_get_contents($response->baseResponse->getFile()->getPathname()));

        $this->assertSame([1 => ['Name of Honor Graduate', 'Course', 'Honors Received', 'Date of Graduation']], array_map('array_values', \App\Support\Hge\SpreadsheetReader::readXlsx($copy)));
    }

    public function test_only_an_administrator_can_review(): void
    {
        $upload = $this->upload();
        $user = User::factory()->create(['role' => UserRole::User]);

        $this->actingAs($user)->get("/hge/review/{$upload->id}")->assertForbidden();
        $this->actingAs($user)->postJson("/hge/review/{$upload->id}/save", ['rows' => [$this->row('A, A')]])->assertForbidden();
        $this->actingAs($user)->putJson("/hge/review/{$upload->id}/draft", ['rows' => []])->assertForbidden();
        $this->actingAs($user)->postJson("/hge/review/{$upload->id}/import", [])->assertForbidden();
        $this->assertSame(0, HgeGraduate::count());
    }

    public function test_the_school_of_the_upload_decides_where_new_records_go(): void
    {
        $school = HgeSchool::factory()->create();
        $upload = HgeUpload::factory()->create(['school_id' => $school->id, 'extraction_status' => UploadStatus::Extracted]);

        $this->save($upload, [$this->row('A, A')])->assertOk();

        $this->assertSame($school->id, HgeGraduate::firstOrFail()->school_id);
    }
}

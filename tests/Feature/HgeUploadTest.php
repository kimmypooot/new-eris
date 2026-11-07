<?php

namespace Tests\Feature;

use App\Enums\UploadStatus;
use App\Enums\UserRole;
use App\Jobs\ExtractUploadChunk;
use App\Models\HgeDraft;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\Extraction\ExtractionProgress;
use App\Support\Hge\TemplateSheet;
use App\Support\Hge\UploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class HgeUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
        Cache::flush();
        config(['hge.ai.slots' => [['provider' => 'gemini', 'key' => 'k1', 'expires' => null]]]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function pdf(string $name = 'list.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
    }

    /**
     * A filled-in template with the standard layout: header block, a blank row, the column header, graduates.
     *
     * @param  list<list<mixed>>  $graduates
     */
    private function template(string $school = 'SAMPLE UNIVERSITY', string $campus = '', string $date = '24/07/2025', string $year = '2025', ?array $graduates = null): UploadedFile
    {
        $graduates ??= [[1, 'Dela Cruz', 'Juan', 'Santos', 'cum laude', 'bs information technology'], [2, 'Reyes', 'Ana', '', 'Magna  Cum Laude', 'BSN']];
        $path = tempnam(sys_get_temp_dir(), 'hge').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);

        foreach ([[$school], [$campus === '' ? ' ' : $campus], [$date], [$year], [' '], TemplateSheet::COLUMN_HEADERS, ...$graduates] as $row) {
            $writer->addRow(Row::fromValues($row));
        }

        $writer->close();

        return new UploadedFile($path, 'template.xlsx', null, null, true);
    }

    public function test_an_admin_uploads_a_pdf_for_a_school(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => 'ORMOC']);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/hge/upload', ['school_id' => $school->id, 'school_year' => '2025', 'file' => $this->pdf()])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('upload.school', 'SAMPLE UNIVERSITY-ORMOC')
            ->assertJsonPath('upload.can_extract', true);

        $upload = HgeUpload::firstOrFail();
        $this->assertSame('SAMPLE_UNIVERSITY_ORMOC_2025_1.pdf', $upload->stored_filename);
        $this->assertSame('pdfs/SAMPLE_UNIVERSITY_ORMOC_2025_1.pdf', $upload->path);
        $this->assertSame('list.pdf', $upload->original_filename);
        $this->assertSame(UploadStatus::Pending, $upload->extraction_status);
        $this->assertSame($admin->id, $upload->uploaded_by);
        $this->assertSame(64, strlen($upload->file_hash));
        Storage::disk('hge')->assertExists($upload->path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.upload.created', 'subject_id' => $upload->id]);
    }

    public function test_a_second_list_for_the_same_school_year_needs_confirming_and_never_overwrites(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => '']);
        $admin = $this->admin();
        $send = fn (array $extra = []) => $this->actingAs($admin)->postJson('/hge/upload', ['school_id' => $school->id, 'school_year' => '2025', 'file' => $this->pdf(), ...$extra]);

        $send()->assertOk();
        $send()->assertStatus(409)->assertJsonPath('status', 'duplicate')->assertJsonPath('existing.original_filename', 'list.pdf');
        $this->assertSame(1, HgeUpload::count());

        $send(['confirm_duplicate' => 1])->assertOk();

        $this->assertSame(['SAMPLE_UNIVERSITY_2025_1.pdf', 'SAMPLE_UNIVERSITY_2025_dup01.pdf'], HgeUpload::orderBy('id')->pluck('stored_filename')->all());
        $this->assertSame([1, 2], HgeUpload::orderBy('id')->pluck('upload_number')->all());
    }

    public function test_a_school_that_is_typed_is_created_once_in_capitals(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/hge/upload', ['school_name' => ' new college ', 'school_year' => '2024', 'file' => $this->pdf()])->assertOk();
        $this->actingAs($admin)->postJson('/hge/upload', ['school_name' => 'NEW College', 'school_year' => '2023', 'file' => $this->pdf()])->assertOk();

        $this->assertSame(['NEW COLLEGE'], HgeSchool::pluck('school_name')->all());
        $this->assertSame(2, HgeUpload::count());
    }

    public function test_a_file_is_judged_by_its_content_not_its_name(): void
    {
        $school = HgeSchool::factory()->create();
        // A real file (the fake one guesses its type from its name): text called list.pdf.
        $path = tempnam(sys_get_temp_dir(), 'hge');
        file_put_contents($path, 'this is just text');
        $disguised = new UploadedFile($path, 'list.pdf', 'application/pdf', null, true);

        $this->actingAs($this->admin())->postJson('/hge/upload', ['school_id' => $school->id, 'school_year' => '2025', 'file' => $disguised])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        @unlink($path);

        $this->assertSame(0, HgeUpload::count());
        $this->assertSame([], Storage::disk('hge')->allFiles());
    }

    public function test_a_photo_is_stored_as_an_image(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'PHOTO COLLEGE', 'campus' => '']);

        $this->actingAs($this->admin())->postJson('/hge/upload', ['school_id' => $school->id, 'school_year' => '2025', 'file' => UploadedFile::fake()->image('scan.png', 50, 50)])->assertOk();

        $this->assertSame('pdfs/PHOTO_COLLEGE_2025_1.png', HgeUpload::firstOrFail()->path);
    }

    public function test_the_school_and_year_are_required_and_checked(): void
    {
        $this->actingAs($this->admin())->postJson('/hge/upload', ['school_year' => '20x5', 'file' => $this->pdf()])
            ->assertStatus(422)->assertJsonValidationErrors(['school_name', 'school_year']);
    }

    public function test_the_uploaded_template_is_loaded_at_once_and_its_rows_staged(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => '']);

        $this->actingAs($this->admin())->postJson('/hge/upload/template', ['file' => $this->template()])
            ->assertOk()
            ->assertJsonPath('message', '2 record(s) loaded from the template.');

        $upload = HgeUpload::firstOrFail();
        $this->assertSame($school->id, $upload->school_id);
        $this->assertSame('2025', $upload->school_year);
        $this->assertSame('templates/SAMPLE_UNIVERSITY_2025_1.xlsx', $upload->path);
        $this->assertSame(UploadStatus::Extracted, $upload->extraction_status);
        Storage::disk('hge')->assertExists($upload->path);

        $rows = HgeDraft::firstOrFail()->rows;
        $this->assertSame(['DELA CRUZ, JUAN SANTOS', 'REYES, ANA'], array_column($rows, 'graduate_name'));
        $this->assertSame('BS INFORMATION TECHNOLOGY', $rows[0]['course']);
        $this->assertSame('MAGNA CUM LAUDE', $rows[1]['latin_honor']);
        $this->assertSame('2025-07-24', $rows[0]['graduation_date']);
        $this->assertSame(2025, $rows[0]['graduation_year']);
        $this->assertSame('template', $rows[0]['source']);
    }

    public function test_a_template_for_an_unknown_school_is_refused_and_creates_nothing(): void
    {
        $this->actingAs($this->admin())->postJson('/hge/upload/template', ['file' => $this->template('GHOST SCHOOL')])
            ->assertStatus(422)->assertJsonPath('status', 'school_not_found');

        $this->assertSame(0, HgeSchool::count());
        $this->assertSame(0, HgeUpload::count());
    }

    public function test_a_template_with_a_bad_row_names_the_excel_row(): void
    {
        HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => '']);
        $file = $this->template(graduates: [[1, 'Dela Cruz', 'Juan', '', 'cum laude', 'BSIT'], [2, 'Reyes', '', '', 'cum laude', 'BSN']]);

        $this->actingAs($this->admin())->postJson('/hge/upload/template', ['file' => $file])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Excel row(s) 8 '));

        $this->assertSame(0, HgeUpload::count());
    }

    public function test_a_second_template_for_the_same_school_year_asks_first(): void
    {
        HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => '']);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/hge/upload/template', ['file' => $this->template()])->assertOk();
        $this->actingAs($admin)->postJson('/hge/upload/template', ['file' => $this->template()])->assertStatus(409);
        $this->actingAs($admin)->postJson('/hge/upload/template', ['file' => $this->template(), 'confirm_duplicate' => 1])->assertOk();

        $this->assertSame('SAMPLE_UNIVERSITY_2025_dup01.xlsx', HgeUpload::orderByDesc('id')->first()->stored_filename);
    }

    public function test_a_file_that_is_not_a_workbook_is_refused(): void
    {
        $bogus = UploadedFile::fake()->createWithContent('template.xlsx', 'not a workbook');

        $this->actingAs($this->admin())->postJson('/hge/upload/template', ['file' => $bogus])->assertStatus(422);

        $this->assertSame(0, HgeUpload::count());
    }

    public function test_the_template_download_is_a_workbook_for_that_school_and_reads_back(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => 'ORMOC']);

        $response = $this->actingAs($this->admin())->get("/hge/upload/template?school_id={$school->id}");

        $response->assertOk()->assertDownload('Latin_Honor_Template_SAMPLE_UNIVERSITY_ORMOC.xlsx');
        $copy = tempnam(sys_get_temp_dir(), 'hge').'.xlsx';
        file_put_contents($copy, $response->streamedContent() ?: file_get_contents($response->baseResponse->getFile()->getPathname()));

        $grid = TemplateSheet::read($copy);
        @unlink($copy);

        $this->assertSame('SAMPLE UNIVERSITY', $grid[1][1]);
        $this->assertSame('ORMOC', $grid[2][1]);
        $this->assertSame(TemplateSheet::COLUMN_HEADERS, array_values($grid[6]));
        // Fill in the date and year, and the blank template parses as far as "no graduates".
        $filled = array_replace($grid, [3 => [1 => '24/07/2025'], 4 => [1 => '2025']]);
        $this->assertSame('The template has no graduate records to import.', TemplateSheet::parse($filled)['message']);
    }

    public function test_starting_a_reading_queues_the_job_and_marks_it_running(): void
    {
        Queue::fake();
        $upload = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Pending]);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/hge/uploads/{$upload->id}/extract")->assertOk()->assertJsonPath('status', 'started');

        Queue::assertPushed(ExtractUploadChunk::class, fn (ExtractUploadChunk $job) => $job->uploadId === $upload->id && ! $job->continuing && $job->userId === $admin->id);
        $this->assertTrue(ExtractionProgress::isRunning($upload->id));

        $this->actingAs($admin)->postJson("/hge/uploads/{$upload->id}/extract")->assertStatus(409);
        Queue::assertPushed(ExtractUploadChunk::class, 1);
    }

    public function test_continue_only_resumes_an_upload_that_stopped_part_way(): void
    {
        Queue::fake();
        $stopped = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Draft, 'total_pages' => 6, 'extracted_through_page' => 2]);
        $whole = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Pending]);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/hge/uploads/{$stopped->id}/extract", ['continue' => 1])->assertOk();
        $this->actingAs($admin)->postJson("/hge/uploads/{$whole->id}/extract", ['continue' => 1])->assertOk();

        Queue::assertPushed(ExtractUploadChunk::class, fn (ExtractUploadChunk $job) => $job->uploadId === $stopped->id && $job->continuing);
        Queue::assertPushed(ExtractUploadChunk::class, fn (ExtractUploadChunk $job) => $job->uploadId === $whole->id && ! $job->continuing);
    }

    public function test_a_saved_upload_a_template_and_a_missing_key_cannot_be_started(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $reviewed = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Reviewed]);
        $template = HgeUpload::factory()->create(['stored_filename' => 'A_2025_1.xlsx', 'extraction_status' => UploadStatus::Extracted]);
        $pending = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Pending]);

        $this->actingAs($admin)->postJson("/hge/uploads/{$reviewed->id}/extract")->assertStatus(422);
        $this->actingAs($admin)->postJson("/hge/uploads/{$template->id}/extract")->assertStatus(422);

        config(['hge.ai.slots' => [['provider' => 'gemini', 'key' => '', 'expires' => null]]]);
        $this->actingAs($admin)->postJson("/hge/uploads/{$pending->id}/extract")->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'HGE_AI_KEY'));

        Queue::assertNothingPushed();
    }

    public function test_progress_reports_the_live_state_or_idle(): void
    {
        $upload = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Draft, 'total_pages' => 6, 'extracted_through_page' => 2]);
        $admin = $this->admin();

        $this->actingAs($admin)->getJson("/hge/uploads/{$upload->id}/progress")
            ->assertJsonPath('state', 'idle')->assertJsonPath('can_continue', true)->assertJsonPath('upload_status', 'draft');

        ExtractionProgress::running($upload->id, 40, 'Reading…');

        $this->actingAs($admin)->getJson("/hge/uploads/{$upload->id}/progress")
            ->assertJsonPath('state', 'running')->assertJsonPath('percent', 40)->assertJsonPath('label', 'Reading…');
    }

    public function test_the_page_shows_schools_recent_uploads_and_key_status_without_any_key(): void
    {
        config(['hge.ai.slots' => [['provider' => 'claude', 'key' => 'sk-abcdef-9999', 'expires' => null]]]);
        HgeUpload::factory()->create();
        HgeSchool::factory()->create(['status' => 'disabled']);

        $this->actingAs($this->admin())->get('/hge/upload')
            ->assertInertia(fn ($page) => $page
                ->component('Hge/Upload/Index')
                ->has('recent', 1)
                ->has('schools', 1)
                ->where('ai.usable', true)
                ->where('ai.slots.0.masked', '••••9999')
                ->missing('ai.slots.0.key'));
    }

    public function test_only_an_admin_can_use_the_upload_endpoints(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);
        $upload = HgeUpload::factory()->create();

        $this->actingAs($user)->get('/hge/upload')->assertForbidden();
        $this->actingAs($user)->postJson('/hge/upload', [])->assertForbidden();
        $this->actingAs($user)->postJson('/hge/upload/template', [])->assertForbidden();
        $this->actingAs($user)->postJson("/hge/uploads/{$upload->id}/extract")->assertForbidden();
        $this->actingAs($user)->getJson("/hge/uploads/{$upload->id}/progress")->assertForbidden();
    }

    public function test_the_upload_page_needs_a_signed_in_user(): void
    {
        $this->get('/hge/upload')->assertRedirect('/login');
    }

    public function test_the_stored_name_marks_later_lists_as_duplicates(): void
    {
        $this->assertSame('ST_PAUL_S_COLLEGE_2025_1.pdf', UploadService::storedFilename("St. Paul's College", '2025', 1));
        $this->assertSame('SAMPLE_UNIVERSITY_ORMOC_2025_dup02.xlsx', UploadService::storedFilename('Sample University', '2025', 3, 'Ormoc', 'xlsx'));
    }
}

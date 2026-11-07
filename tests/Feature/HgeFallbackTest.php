<?php

namespace Tests\Feature;

use App\Enums\UploadStatus;
use App\Jobs\ExtractUploadFallback;
use App\Models\HgeDraft;
use App\Models\HgeOcrKeyword;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\Extraction\ExtractionProgress;
use App\Support\Hge\Extraction\FallbackRunner;
use App\Support\Hge\Extraction\OcrExtractor;
use App\Support\Hge\Extraction\OcrTools;
use App\Support\Hge\Extraction\PdfTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HgeFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURES = __DIR__.'/../fixtures/hge/';

    /** @var list<array{int, string}> the progress the runner reported */
    private array $reported = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
        Cache::flush();
        config(['hge.ai.slots' => [['provider' => 'gemini', 'key' => 'k1', 'expires' => null]]]);
    }

    private function upload(string $fixture, string $extension = 'pdf', array $attributes = []): HgeUpload
    {
        $path = "pdfs/LIST_2025_1.{$extension}";
        Storage::disk('hge')->put($path, file_get_contents(self::FIXTURES.$fixture));

        return HgeUpload::factory()->create([
            'school_id' => HgeSchool::factory(),
            'school_year' => '2025',
            'stored_filename' => "LIST_2025_1.{$extension}",
            'path' => $path,
            'extraction_status' => UploadStatus::Pending,
            ...$attributes,
        ]);
    }

    /**
     * A Ghostscript that "rasterises" to `$pages` empty PNG files, and a Tesseract that
     * answers with the given texts (one per page) and counts how often it was asked.
     *
     * @param  list<string>  $texts
     * @param  list<string>  $missing
     */
    private function runner(array $texts = [], array $missing = [], int $pages = 1): FallbackRunner
    {
        $pdf = new class($pages) extends PdfTools
        {
            public function __construct(private readonly int $pages) {}

            public function rasterize(string $path, string $folder): array
            {
                return array_map(function (int $page) use ($folder): string {
                    file_put_contents($image = "{$folder}/page_".sprintf('%03d', $page).'.png', 'png');

                    return $image;
                }, range(1, $this->pages));
            }
        };

        $tools = new class($pdf, $texts, $missing) extends OcrTools
        {
            public int $asked = 0;

            public function __construct(PdfTools $pdf, private readonly array $texts, private readonly array $missing)
            {
                parent::__construct($pdf);
            }

            public function missingFor(bool $isImage): array
            {
                return $this->missing;
            }

            public function recognize(string $imagePath): ?string
            {
                return $this->texts[$this->asked++] ?? '';
            }
        };

        $this->app->instance(OcrTools::class, $tools);

        return new FallbackRunner($pdf, $tools);
    }

    private function runMode(FallbackRunner $runner, HgeUpload $upload, string $mode)
    {
        $this->reported = [];

        return $runner->run($upload->refresh(), $mode, null, function (int $percent, string $label): void {
            $this->reported[] = [$percent, $label];
        });
    }

    public function test_the_text_layer_is_read_and_replaces_an_earlier_ai_draft_and_its_cursor(): void
    {
        $upload = $this->upload('extraction-sample.pdf', attributes: ['extraction_status' => UploadStatus::Draft, 'total_pages' => 6, 'extracted_through_page' => 2]);
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => [['graduate_name' => 'OLD, AI ROW']]]);

        $outcome = $this->runMode($this->runner(), $upload, 'text');

        $this->assertTrue($outcome->ok);
        $this->assertSame(9, $outcome->rows);
        $rows = HgeDraft::firstOrFail()->rows;
        $this->assertCount(9, $rows);
        $this->assertSame('text', $rows[0]['source']);
        $this->assertSame(2026, $rows[0]['graduation_year']);
        $upload->refresh();
        $this->assertSame(UploadStatus::Extracted, $upload->extraction_status);
        $this->assertNull($upload->total_pages);
        $this->assertSame(0, $upload->extracted_through_page);
    }

    public function test_a_scan_has_no_text_layer_and_the_earlier_draft_survives(): void
    {
        $upload = $this->upload('scanned-sample.pdf');
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => [['graduate_name' => 'KEEP, ME']]]);

        $outcome = $this->runMode($this->runner(), $upload, 'text');

        $this->assertFalse($outcome->ok);
        $this->assertStringContainsString('Try OCR', $outcome->message);
        $this->assertSame('KEEP, ME', HgeDraft::firstOrFail()->rows[0]['graduate_name']);
    }

    public function test_a_photo_has_no_text_layer(): void
    {
        $outcome = $this->runMode($this->runner(), $this->upload('scanned-sample.pdf', 'png'), 'text');

        $this->assertFalse($outcome->ok);
        $this->assertStringContainsString('no text layer', $outcome->message);
    }

    public function test_ocr_tries_the_text_layer_first_and_never_runs_when_it_works(): void
    {
        $runner = $this->runner(['should not be read']);

        $outcome = $this->runMode($runner, $this->upload('extraction-sample.pdf'), 'ocr');

        $this->assertTrue($outcome->ok);
        $this->assertSame('text', HgeDraft::firstOrFail()->rows[0]['source']);
        $this->assertSame(0, $this->app->make(OcrTools::class)->asked);
    }

    public function test_ocr_reads_a_scan_page_by_page_and_reports_real_percentages(): void
    {
        $page = file_get_contents(self::FIXTURES.'ditto-sample-ocr-output.txt');
        $runner = $this->runner([$page, ''], pages: 2);
        $upload = $this->upload('scanned-sample.pdf');

        $outcome = $this->runMode($runner, $upload, 'ocr');

        $this->assertTrue($outcome->ok);
        $this->assertSame(25, $outcome->rows);
        $rows = HgeDraft::firstOrFail()->rows;
        $this->assertSame('ocr', $rows[0]['source']);
        $this->assertSame('SUMMA CUM LAUDE', $rows[0]['latin_honor']);
        $this->assertSame(UploadStatus::Extracted, $upload->refresh()->extraction_status);
        $this->assertContains([75, 'Reading page 1 of 2 (OCR)…'], $this->reported);
        $this->assertContains([95, 'Reading page 2 of 2 (OCR)…'], $this->reported);
    }

    public function test_the_administrators_course_keywords_reach_the_ocr_parser(): void
    {
        HgeOcrKeyword::create(['keyword' => 'BSCRIM']);
        $runner = $this->runner(["DEGREE/COURSE\n1 SANTOS, JUAN D. BSCRIM CUM LAUDE APRIL 24, 2026\n"]);

        $this->runMode($runner, $this->upload('scanned-sample.pdf'), 'ocr');

        $row = HgeDraft::firstOrFail()->rows[0];
        $this->assertSame('BSCRIM', $row['course']);
        $this->assertSame('SANTOS, JUAN D.', $row['graduate_name']);
    }

    public function test_ocr_without_the_programs_says_which_are_missing_and_changes_nothing(): void
    {
        $upload = $this->upload('scanned-sample.pdf');

        $outcome = $this->runMode($this->runner(missing: ['ghostscript', 'tesseract']), $upload, 'ocr');

        $this->assertFalse($outcome->ok);
        $this->assertSame('OCR needs Ghostscript and Tesseract, which are not installed on the server.', $outcome->message);
        $this->assertSame(0, HgeDraft::count());
    }

    public function test_a_page_nothing_could_be_read_from_is_a_failure_that_points_to_the_template(): void
    {
        $outcome = $this->runMode($this->runner(['just noise']), $this->upload('scanned-sample.pdf'), 'ocr');

        $this->assertFalse($outcome->ok);
        $this->assertStringContainsString('Excel template', $outcome->message);
    }

    public function test_a_photo_is_read_by_ocr_directly_without_ghostscript(): void
    {
        $text = "DEGREE/COURSE\n1 SANTOS, JUAN D. BSIT CUM LAUDE APRIL 24, 2026\n";
        $pdf = new class extends PdfTools
        {
            public function rasterize(string $path, string $folder): array
            {
                throw new \LogicException('a photo must not be rasterised');
            }
        };
        $tools = new class($pdf, $text) extends OcrTools
        {
            public function __construct(PdfTools $pdf, private readonly string $text)
            {
                parent::__construct($pdf);
            }

            public function recognize(string $imagePath): ?string
            {
                return $this->text;
            }
        };
        $photo = tempnam(sys_get_temp_dir(), 'hge').'.png';
        file_put_contents($photo, 'png');

        $result = (new OcrExtractor($pdf, $tools))->extract($photo);
        @unlink($photo);

        $this->assertTrue($result->ok);
        $this->assertSame('ocr', $result->rows[0]['source']);
    }

    public function test_ocr_leaves_no_page_images_behind(): void
    {
        $before = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'hge_ocr_*') ?: [];

        $this->runMode($this->runner(["1 SANTOS, JUAN D. BSIT CUM LAUDE APRIL 24, 2026\n"], pages: 3), $this->upload('scanned-sample.pdf'), 'ocr');

        $this->assertSame($before, glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'hge_ocr_*') ?: []);
    }

    public function test_the_job_reports_done_or_the_reason_it_failed(): void
    {
        $good = $this->upload('extraction-sample.pdf');
        (new ExtractUploadFallback($good->id, 'text'))->handle($this->runner());

        $this->assertSame('done', ExtractionProgress::read($good->id)['state']);
        $this->assertSame('9 record(s) staged for review.', ExtractionProgress::read($good->id)['message']);

        $scan = $this->upload('scanned-sample.pdf', attributes: ['stored_filename' => 'SCAN_2025_1.pdf']);
        (new ExtractUploadFallback($scan->id, 'text'))->handle($this->runner());

        $this->assertSame('error', ExtractionProgress::read($scan->id)['state']);
        $this->assertStringContainsString('Try OCR', ExtractionProgress::read($scan->id)['message']);
    }

    public function test_the_job_runs_on_the_long_queue_with_room_for_ocr(): void
    {
        $job = new ExtractUploadFallback(1, 'ocr');

        $this->assertSame('hge', $job->queue);
        $this->assertGreaterThan(300, $job->timeout);
        $this->assertGreaterThan($job->timeout, config('queue.connections.hge.retry_after'));
    }

    public function test_text_reading_is_queued_without_any_ai_key(): void
    {
        Queue::fake();
        config(['hge.ai.slots' => [['provider' => 'gemini', 'key' => '', 'expires' => null]]]);
        $upload = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Pending]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson("/hge/uploads/{$upload->id}/extract", ['mode' => 'text'])->assertOk();

        Queue::assertPushed(ExtractUploadFallback::class, fn (ExtractUploadFallback $job) => $job->uploadId === $upload->id && $job->mode === 'text' && $job->userId === $admin->id);
        Queue::assertNotPushed(\App\Jobs\ExtractUploadChunk::class);
    }

    public function test_ocr_is_only_queued_when_its_programs_are_installed(): void
    {
        Queue::fake();
        $upload = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Failed]);
        $admin = User::factory()->admin()->create();

        $this->runner(missing: ['tesseract']);
        $this->actingAs($admin)->postJson("/hge/uploads/{$upload->id}/extract", ['mode' => 'ocr'])
            ->assertStatus(422)->assertJsonPath('message', 'OCR needs Tesseract, which is not installed on the server.');
        Queue::assertNothingPushed();

        $this->runner();
        $this->actingAs($admin)->postJson("/hge/uploads/{$upload->id}/extract", ['mode' => 'ocr'])->assertOk();
        Queue::assertPushed(ExtractUploadFallback::class, fn (ExtractUploadFallback $job) => $job->mode === 'ocr');
    }

    public function test_text_mode_is_refused_for_a_photo_and_an_unknown_mode_means_ai(): void
    {
        Queue::fake();
        $photo = HgeUpload::factory()->create(['stored_filename' => 'A_2025_1.png', 'extraction_status' => UploadStatus::Pending]);
        $pdf = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Pending]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson("/hge/uploads/{$photo->id}/extract", ['mode' => 'text'])->assertStatus(422);
        $this->actingAs($admin)->postJson("/hge/uploads/{$pdf->id}/extract", ['mode' => 'nonsense'])->assertOk();

        Queue::assertPushed(\App\Jobs\ExtractUploadChunk::class, 1);
        Queue::assertNotPushed(ExtractUploadFallback::class);
    }

    public function test_the_summary_offers_the_fallback_for_lists_but_not_templates_or_saved_ones(): void
    {
        $admin = User::factory()->admin()->create();
        $pdf = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Draft, 'total_pages' => 6, 'extracted_through_page' => 2]);
        $template = HgeUpload::factory()->create(['stored_filename' => 'A_2025_1.xlsx', 'extraction_status' => UploadStatus::Extracted]);
        $saved = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Reviewed]);

        $this->actingAs($admin)->getJson("/hge/uploads/{$pdf->id}/progress")->assertJsonPath('can_fallback', true)->assertJsonPath('is_image', false);
        $this->actingAs($admin)->getJson("/hge/uploads/{$template->id}/progress")->assertJsonPath('can_fallback', false);
        $this->actingAs($admin)->getJson("/hge/uploads/{$saved->id}/progress")->assertJsonPath('can_fallback', false);
    }

    public function test_the_page_reports_which_programs_are_installed(): void
    {
        $this->runner(missing: ['tesseract']);

        $this->actingAs(User::factory()->admin()->create())->get('/hge/upload')
            ->assertInertia(fn ($page) => $page->has('tools.ghostscript')->has('tools.tesseract'));
    }
}

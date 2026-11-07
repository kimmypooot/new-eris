<?php

namespace Tests\Feature;

use App\Enums\UploadStatus;
use App\Jobs\ExtractUploadChunk;
use App\Models\HgeDraft;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\Extraction\ChunkOutcome;
use App\Support\Hge\Extraction\ChunkRunner;
use App\Support\Hge\Extraction\ExtractionProgress;
use App\Support\Hge\Extraction\PdfTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HgeChunkRunnerTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{int, int}> the page ranges the fake Ghostscript was asked for */
    private array $sliced = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
        Cache::flush();
        config(['hge.ai.chunk_page_size' => 2, 'hge.ai.slots' => [['provider' => 'gemini', 'key' => 'k1', 'expires' => null]]]);
    }

    private function runner(?int $pages): ChunkRunner
    {
        $test = $this;

        return new ChunkRunner(new class($pages, $test) extends PdfTools
        {
            public function __construct(private readonly ?int $pages, private readonly HgeChunkRunnerTest $test) {}

            public function countPages(string $path): ?int
            {
                return $this->pages;
            }

            public function slice(string $path, int $first, int $last): ?string
            {
                $this->test->recordSlice($first, $last);
                $copy = tempnam(sys_get_temp_dir(), 'hge').'.pdf';
                file_put_contents($copy, '%PDF-1.4 slice');

                return $copy;
            }
        });
    }

    public function recordSlice(int $first, int $last): void
    {
        $this->sliced[] = [$first, $last];
    }

    private function upload(string $extension = 'pdf', string $schoolYear = '2025', array $attributes = []): HgeUpload
    {
        $path = "pdfs/LIST_2025_1.{$extension}";
        Storage::disk('hge')->put($path, $extension === 'pdf' ? '%PDF-1.4 original' : 'imagebytes');

        return HgeUpload::factory()->create([
            'school_id' => HgeSchool::factory(),
            'school_year' => $schoolYear,
            'stored_filename' => "LIST_2025_1.{$extension}",
            'path' => $path,
            'extraction_status' => UploadStatus::Pending,
            ...$attributes,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(string ...$names): array
    {
        return array_map(fn (string $name) => ['graduate_name' => $name, 'course' => 'BSIT', 'latin_honor' => 'CUM LAUDE', 'graduation_date' => '2025-05-30'], $names);
    }

    private function gemini(array $items): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($items)]]]]]];
    }

    private function runChunk(ChunkRunner $runner, HgeUpload $upload, bool $continuing = false): ChunkOutcome
    {
        return $runner->run($upload->refresh(), $continuing, microtime(true), null, fn () => null);
    }

    public function test_the_first_chunk_reads_two_pages_and_stages_the_rows(): void
    {
        Http::fake(['*' => Http::response($this->gemini($this->items('A, A', 'B, B')))]);
        $upload = $this->upload();

        $outcome = $this->runChunk($this->runner(5), $upload);

        $this->assertTrue($outcome->ok);
        $this->assertSame(2, $outcome->rows);
        $this->assertTrue($outcome->hasMore);
        $this->assertSame([[1, 2]], $this->sliced);

        $upload->refresh();
        $this->assertSame(UploadStatus::Draft, $upload->extraction_status);
        $this->assertSame([5, 2], [$upload->total_pages, $upload->extracted_through_page]);

        $rows = HgeDraft::firstOrFail()->rows;
        $this->assertSame(['A, A', 'B, B'], array_column($rows, 'graduate_name'));
        $this->assertSame(2025, $rows[0]['graduation_year']);
    }

    public function test_later_chunks_append_and_the_last_one_says_nothing_remains(): void
    {
        Http::fake(['*' => Http::sequence()->push($this->gemini($this->items('A, A', 'B, B')))->push($this->gemini($this->items('C, C', 'D, D')))->push($this->gemini($this->items('E, E')))]);
        $upload = $this->upload();
        $runner = $this->runner(5);

        $this->runChunk($runner, $upload);
        $second = $this->runChunk($runner, $upload, continuing: true);
        $third = $this->runChunk($runner, $upload, continuing: true);

        $this->assertTrue($second->hasMore);
        $this->assertFalse($third->hasMore);
        $this->assertSame([[1, 2], [3, 4], [5, 5]], $this->sliced);
        $this->assertSame(['A, A', 'B, B', 'C, C', 'D, D', 'E, E'], array_column(HgeDraft::firstOrFail()->rows, 'graduate_name'));
        $this->assertSame(5, $upload->refresh()->extracted_through_page);
    }

    public function test_a_failed_fresh_attempt_keeps_the_staged_rows_it_would_have_replaced(): void
    {
        $upload = $this->upload(attributes: ['total_pages' => 5, 'extracted_through_page' => 2]);
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => $this->items('KEEP, ME')]);
        Http::fake(['*' => Http::response(['error' => 'quota'], 429)]);

        $outcome = $this->runChunk($this->runner(5), $upload);

        $this->assertFalse($outcome->ok);
        $this->assertStringContainsString('quota', $outcome->message);
        $this->assertStringContainsString('Pages 1–2 were not extracted', $outcome->message);
        $this->assertSame(['KEEP, ME'], array_column(HgeDraft::firstOrFail()->rows, 'graduate_name'));
    }

    public function test_a_successful_fresh_attempt_replaces_earlier_staged_rows(): void
    {
        $upload = $this->upload();
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => $this->items('OLD, ONE')]);
        Http::fake(['*' => Http::response($this->gemini($this->items('NEW, ONE')))]);

        $this->runChunk($this->runner(2), $upload);

        $this->assertSame(['NEW, ONE'], array_column(HgeDraft::firstOrFail()->rows, 'graduate_name'));
    }

    public function test_a_failed_chunk_does_not_move_the_cursor_so_continue_retries_it(): void
    {
        Http::fake(['*' => Http::sequence()->push($this->gemini($this->items('A, A', 'B, B')))->push([], 500)->push([], 500)->push([], 500)->push($this->gemini($this->items('C, C')))]);
        $upload = $this->upload();
        $runner = $this->runner(4);

        $this->runChunk($runner, $upload);
        $failed = $this->runChunk($runner, $upload, continuing: true);

        $this->assertFalse($failed->ok);
        $this->assertSame(2, $upload->refresh()->extracted_through_page);
        $this->assertSame(2, count(HgeDraft::firstOrFail()->rows));
    }

    public function test_a_photo_is_one_page_sent_as_stored_without_ghostscript(): void
    {
        Http::fake(['*' => Http::response($this->gemini($this->items('PHOTO, ONE')))]);
        $upload = $this->upload('png');

        $outcome = $this->runChunk($this->runner(null), $upload);

        $this->assertTrue($outcome->ok);
        $this->assertFalse($outcome->hasMore);
        $this->assertSame([], $this->sliced);
        $this->assertSame(1, $upload->refresh()->total_pages);
        Http::assertSent(fn (Request $request) => $request->data()['contents'][0]['parts'][1]['inline_data']['mime_type'] === 'image/png');
    }

    public function test_a_pdf_whose_pages_cannot_be_counted_says_ghostscript_may_be_missing(): void
    {
        Http::fake();

        $outcome = $this->runChunk($this->runner(null), $this->upload());

        $this->assertFalse($outcome->ok);
        $this->assertStringContainsString('Ghostscript', $outcome->message);
        Http::assertNothingSent();
    }

    public function test_claude_is_tried_first_and_gemini_covers_for_it(): void
    {
        config(['hge.ai.slots' => [
            ['provider' => 'gemini', 'key' => 'g1', 'expires' => null],
            ['provider' => 'claude', 'key' => 'c5', 'expires' => null],
        ]]);
        Http::fake([
            'api.anthropic.com/*' => Http::response(['error' => 'bad key'], 401),
            'generativelanguage.googleapis.com/*' => Http::response($this->gemini($this->items('G, G'))),
        ]);
        $upload = $this->upload();

        $outcome = $this->runChunk($this->runner(2), $upload);

        $this->assertTrue($outcome->ok);
        $order = collect(Http::recorded())->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_HOST))->all();
        $this->assertSame('api.anthropic.com', $order[0]);
        $this->assertSame('generativelanguage.googleapis.com', end($order));
    }

    public function test_an_empty_first_chunk_is_a_failure_but_an_empty_later_one_is_fine(): void
    {
        config(['hge.ai.slots' => [['provider' => 'claude', 'key' => 'c5', 'expires' => null]]]);
        Http::fake(['*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"rows":[]}']]])]);
        $upload = $this->upload();
        $runner = $this->runner(4);

        $first = $this->runChunk($runner, $upload);
        $this->assertFalse($first->ok);

        // A later page with no graduates on it (the signature page) just moves the cursor on.
        $upload->update(['total_pages' => 4, 'extracted_through_page' => 2]);
        HgeDraft::create(['upload_id' => $upload->id, 'rows' => $this->items('A, A')]);
        $later = $this->runChunk($runner, $upload, continuing: true);

        $this->assertTrue($later->ok);
        $this->assertSame(0, $later->rows);
        $this->assertSame(4, $upload->refresh()->extracted_through_page);
    }

    public function test_no_usable_key_fails_without_any_request(): void
    {
        config(['hge.ai.slots' => [['provider' => 'gemini', 'key' => '', 'expires' => null]]]);
        Http::fake();

        $outcome = $this->runChunk($this->runner(2), $this->upload());

        $this->assertFalse($outcome->ok);
        Http::assertNothingSent();
    }

    public function test_the_job_reports_done_when_the_last_chunk_is_staged(): void
    {
        Http::fake(['*' => Http::response($this->gemini($this->items('A, A', 'B, B')))]);
        $upload = $this->upload();

        (new ExtractUploadChunk($upload->id))->handle($this->runner(2));

        $progress = ExtractionProgress::read($upload->id);
        $this->assertSame('done', $progress['state']);
        $this->assertSame('2 record(s) staged for review.', $progress['message']);
    }

    public function test_the_job_queues_the_next_chunk_itself_while_pages_remain(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response($this->gemini($this->items('A, A')))]);
        $upload = $this->upload();

        $user = User::factory()->create();
        (new ExtractUploadChunk($upload->id, userId: $user->id))->handle($this->runner(6));

        Queue::assertPushed(ExtractUploadChunk::class, fn (ExtractUploadChunk $job) => $job->uploadId === $upload->id && $job->continuing && $job->userId === $user->id);
        $progress = ExtractionProgress::read($upload->id);
        $this->assertSame('running', $progress['state']);
        $this->assertSame(38, $progress['percent']);
    }

    public function test_the_job_stops_and_says_why_when_a_chunk_fails(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['error' => 'quota'], 429)]);
        $upload = $this->upload();

        (new ExtractUploadChunk($upload->id))->handle($this->runner(6));

        Queue::assertNothingPushed();
        $progress = ExtractionProgress::read($upload->id);
        $this->assertSame('error', $progress['state']);
        $this->assertStringContainsString('quota', $progress['message']);
        $this->assertFalse(ExtractionProgress::isRunning($upload->id));
    }

    public function test_an_unexpected_error_in_the_job_is_reported_not_thrown(): void
    {
        Http::fake(['*' => fn () => throw new \LogicException('boom')]);
        $upload = $this->upload();

        (new ExtractUploadChunk($upload->id))->handle($this->runner(2));

        $this->assertSame('error', ExtractionProgress::read($upload->id)['state']);
    }

    public function test_the_job_for_a_removed_upload_just_clears_its_state(): void
    {
        ExtractionProgress::running(999, 5, 'x');

        (new ExtractUploadChunk(999))->handle($this->runner(2));

        $this->assertNull(ExtractionProgress::read(999));
    }

    public function test_the_next_page_range_stops_at_the_last_page(): void
    {
        $this->assertSame(['first' => 1, 'last' => 2], PdfTools::nextRange(0, 5, 2));
        $this->assertSame(['first' => 5, 'last' => 5], PdfTools::nextRange(4, 5, 2));
        $this->assertNull(PdfTools::nextRange(5, 5, 2));
    }
}

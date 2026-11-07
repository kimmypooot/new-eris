<?php

namespace Tests\Feature;

use App\Support\Hge\Extraction\AiExtractor;
use App\Support\Hge\Extraction\AiKeySlots;
use App\Support\Hge\Extraction\AiUsage;
use App\Support\Hge\Extraction\ClaudeExtractor;
use App\Support\Hge\Extraction\GeminiExtractor;
use App\Support\Hge\Extraction\HonorRows;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HgeExtractorsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->file = tempnam(sys_get_temp_dir(), 'hge').'.pdf';
        file_put_contents($this->file, '%PDF-1.4 test');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function geminiAnswer(array $items): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($items)]]]]]];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function claudeAnswer(array $rows, string $stop = 'end_turn'): array
    {
        return ['stop_reason' => $stop, 'content' => [['type' => 'text', 'text' => json_encode(['rows' => $rows])]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $name = 'DELA CRUZ, JUAN'): array
    {
        return ['graduate_name' => $name, 'course' => 'BSIT', 'latin_honor' => 'cum laude', 'graduation_date' => '2025-05-30'];
    }

    public function test_gemini_returns_normalised_rows(): void
    {
        Http::fake(['*' => Http::response($this->geminiAnswer([$this->row(), ['graduate_name' => ' ', 'course' => 'X'], $this->row('SANTOS, MARIA')]))]);

        $result = (new GeminiExtractor(['k1']))->extract($this->file);

        $this->assertTrue($result->ok);
        $this->assertSame(['DELA CRUZ, JUAN', 'SANTOS, MARIA'], array_column($result->rows, 'graduate_name'));
        $this->assertSame('CUM LAUDE', $result->rows[0]['latin_honor']);
        $this->assertSame('ai', $result->rows[0]['source']);
    }

    public function test_gemini_sends_the_key_in_a_header_not_the_url(): void
    {
        Http::fake(['*' => Http::response($this->geminiAnswer([$this->row()]))]);

        (new GeminiExtractor(['secret-key']))->extract($this->file);

        Http::assertSent(fn (Request $request) => $request->hasHeader('x-goog-api-key', 'secret-key') && ! str_contains($request->url(), 'secret-key'));
    }

    public function test_a_quota_hit_moves_to_the_next_key_at_once(): void
    {
        Http::fake(['*' => Http::sequence()->push(['error' => 'quota'], 429)->push($this->geminiAnswer([$this->row()]))]);

        $result = (new GeminiExtractor(['k1', 'k2']))->extract($this->file);

        $this->assertTrue($result->ok);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->hasHeader('x-goog-api-key', 'k2'));
        $this->assertFalse(AiUsage::isQuotaExhausted());
    }

    public function test_every_key_out_of_quota_is_reported_and_remembered(): void
    {
        Http::fake(['*' => Http::response(['error' => 'quota'], 429)]);

        $result = (new GeminiExtractor(['k1', 'k2']))->extract($this->file);

        $this->assertFalse($result->ok);
        $this->assertTrue($result->quota);
        $this->assertTrue(AiUsage::isQuotaExhausted());
        Http::assertSentCount(2);
    }

    public function test_an_answer_that_is_not_a_list_of_rows_fails_without_blaming_quota(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'not json']]]]]])]);

        $result = (new GeminiExtractor(['k1']))->extract($this->file);

        $this->assertFalse($result->ok);
        $this->assertFalse($result->quota);
    }

    public function test_a_bad_request_is_not_repeated_on_another_key(): void
    {
        Http::fake(['*' => Http::response(['error' => 'bad request'], 400)]);

        $result = (new GeminiExtractor(['k1', 'k2']))->extract($this->file);

        $this->assertFalse($result->ok);
        Http::assertSentCount(1);
    }

    public function test_a_slow_answer_is_told_apart_from_an_unreachable_service(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 180001 milliseconds with 0 bytes received')]);
        $slow = (new GeminiExtractor(['k1', 'k2']))->extract($this->file);

        $this->assertTrue($slow->timedOut);
        $this->assertFalse($slow->unreachable);

        Http::swap(new Factory);
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host')]);
        $down = (new GeminiExtractor(['k1']))->extract($this->file);

        $this->assertTrue($down->unreachable);
        $this->assertFalse($down->timedOut);
    }

    public function test_no_key_or_no_file_fails_quietly(): void
    {
        Http::fake();

        $this->assertFalse((new GeminiExtractor([]))->extract($this->file)->ok);
        $this->assertFalse((new GeminiExtractor(['k1']))->extract('/no/such/file.pdf')->ok);
        Http::assertNothingSent();
    }

    public function test_gemini_calls_are_counted_for_the_usage_gauge(): void
    {
        Http::fake(['*' => Http::response($this->geminiAnswer([$this->row()]))]);

        (new GeminiExtractor(['k1']))->extract($this->file);
        (new GeminiExtractor(['k1']))->extract($this->file);

        $this->assertSame(['configured' => true, 'percent' => 10, 'count' => 2, 'limit' => 20], AiUsage::geminiStats(1));
        $this->assertSame(['configured' => false, 'percent' => 0, 'count' => 0, 'limit' => 0], AiUsage::geminiStats(0));
    }

    public function test_the_usage_tiers_follow_how_much_is_left(): void
    {
        $this->assertSame('Available', AiUsage::tier(40)['label']);
        $this->assertSame('Moderate usage', AiUsage::tier(41)['label']);
        $this->assertSame('Moderate usage', AiUsage::tier(60)['label']);
        $this->assertSame('Low availability', AiUsage::tier(61)['label']);
    }

    public function test_claude_returns_rows_and_sends_the_document_with_the_schema(): void
    {
        Http::fake(['*' => Http::response($this->claudeAnswer([$this->row()]))]);

        $result = (new ClaudeExtractor(['ck']))->extract($this->file);

        $this->assertTrue($result->ok);
        $this->assertSame('DELA CRUZ, JUAN', $result->rows[0]['graduate_name']);
        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->hasHeader('x-api-key', 'ck')
                && $body['messages'][0]['content'][0]['type'] === 'document'
                && $body['output_config']['format']['type'] === 'json_schema'
                && str_contains($body['messages'][0]['content'][1]['text'], '"rows" property');
        });
    }

    public function test_claude_sends_a_photo_as_an_image(): void
    {
        Http::fake(['*' => Http::response($this->claudeAnswer([$this->row()]))]);
        $photo = tempnam(sys_get_temp_dir(), 'hge').'.png';
        file_put_contents($photo, 'png');

        (new ClaudeExtractor(['ck']))->extract($photo);
        @unlink($photo);

        Http::assertSent(fn (Request $request) => $request->data()['messages'][0]['content'][0]['type'] === 'image');
    }

    public function test_claude_reading_an_empty_page_is_an_answer_not_a_failure(): void
    {
        Http::fake(['*' => Http::response($this->claudeAnswer([]))]);

        $result = (new ClaudeExtractor(['ck']))->extract($this->file);

        $this->assertTrue($result->ok);
        $this->assertSame([], $result->rows);
    }

    public function test_a_refusal_or_cut_off_answer_gives_no_rows(): void
    {
        foreach (['refusal', 'max_tokens'] as $stop) {
            Http::fake(['*' => Http::response($this->claudeAnswer([$this->row()], $stop))]);

            $this->assertFalse((new ClaudeExtractor(['ck']))->extract($this->file)->ok, $stop);
        }
    }

    public function test_claude_credit_and_rejected_keys_move_on_and_credit_counts_as_quota(): void
    {
        Http::fake(['*' => Http::sequence()->push([], 401)->push($this->claudeAnswer([$this->row()]))]);
        $this->assertTrue((new ClaudeExtractor(['bad', 'good']))->extract($this->file)->ok);

        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['error' => 'credit'], 402)]);
        $result = (new ClaudeExtractor(['k']))->extract($this->file);

        $this->assertFalse($result->ok);
        $this->assertTrue($result->quota);
    }

    public function test_the_time_budget_cuts_a_request_short_or_refuses_it(): void
    {
        $this->assertSame(180, AiExtractor::timeoutFor(null, 100.0));
        $this->assertSame(180, AiExtractor::timeoutFor(1000.0, 100.0));
        $this->assertSame(60, AiExtractor::timeoutFor(160.0, 100.0));
        $this->assertNull(AiExtractor::timeoutFor(129.0, 100.0));
    }

    public function test_an_extractor_out_of_time_does_not_start_a_request(): void
    {
        Http::fake();
        $extractor = new GeminiExtractor(['k1']);
        $extractor->setDeadline(microtime(true) + 5);

        $result = $extractor->extract($this->file);

        $this->assertTrue($result->timedOut);
        Http::assertNothingSent();
    }

    public function test_rows_get_a_year_from_the_date_or_the_school_year(): void
    {
        $rows = HonorRows::withYears([
            ['graduation_date' => '2024-06-01'],
            ['graduation_date' => null],
        ], HonorRows::fallbackYear('2024-2025'));

        $this->assertSame([2024, 2025], array_column($rows, 'graduation_year'));
        $this->assertNull(HonorRows::fallbackYear('none'));
    }

    public function test_slots_with_a_passed_expiry_are_left_out_and_claude_goes_first(): void
    {
        config(['hge.ai.slots' => [
            ['provider' => 'gemini', 'key' => 'g1', 'expires' => '2026-11-01'],
            ['provider' => 'gemini', 'key' => 'g2', 'expires' => '2026-11-06'],
            ['provider' => 'gemini', 'key' => '', 'expires' => null],
            ['provider' => 'gemini', 'key' => 'g4', 'expires' => 'garbage'],
            ['provider' => 'claude', 'key' => 'c5', 'expires' => null],
        ]]);
        $today = CarbonImmutable::parse('2026-11-06');

        $this->assertSame([2, 4, 5], array_column(AiKeySlots::usable($today), 'slot'));
        $this->assertEquals([
            ['provider' => 'claude', 'keys' => ['c5']],
            ['provider' => 'gemini', 'keys' => ['g2', 'g4']],
        ], AiKeySlots::segments($today));
    }

    public function test_the_status_card_never_carries_a_whole_key_and_warns_before_expiry(): void
    {
        config(['hge.ai.slots' => [['provider' => 'claude', 'key' => 'sk-secret-1234', 'expires' => '2026-11-10']]]);

        $slot = AiKeySlots::all(CarbonImmutable::parse('2026-11-06'))[0];

        $this->assertSame('••••1234', $slot['masked']);
        $this->assertSame('soon', $slot['expiry_state']);
        $this->assertSame(4, $slot['days_left']);
        $this->assertSame('none', AiKeySlots::expiryState(null, CarbonImmutable::today())['state']);
        $this->assertSame('ok', AiKeySlots::expiryState('2026-12-31', CarbonImmutable::parse('2026-11-06'))['state']);
    }

    public function test_a_provider_with_another_behind_it_gets_half_of_the_time_left(): void
    {
        $this->assertSame(130.0, AiKeySlots::segmentDeadline(100.0, 160.0, true));
        $this->assertSame(160.0, AiKeySlots::segmentDeadline(100.0, 160.0, false));
    }
}

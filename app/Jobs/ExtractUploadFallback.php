<?php

namespace App\Jobs;

use App\Models\HgeUpload;
use App\Support\Hge\Extraction\ExtractionProgress;
use App\Support\Hge\Extraction\FallbackRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a whole upload without AI (its text layer, or OCR); see FallbackRunner.
 * OCR of a long list takes minutes, so this job is allowed far longer than an
 * AI chunk; the `hge` queue connection's retry_after is longer still.
 */
class ExtractUploadFallback implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1500;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $uploadId, public string $mode = 'text', public ?int $userId = null)
    {
        $this->onConnection(config('hge.queue.connection'));
        $this->onQueue('hge');
    }

    public function handle(FallbackRunner $runner): void
    {
        $upload = HgeUpload::find($this->uploadId);

        if ($upload === null) {
            ExtractionProgress::clear($this->uploadId);

            return;
        }

        ExtractionProgress::running($upload->id, 5, 'Preparing the document…');

        try {
            $outcome = $runner->run($upload, $this->mode, $this->userId, fn (int $percent, string $label) => ExtractionProgress::running($upload->id, $percent, $label));
        } catch (\Throwable $e) {
            report($e);
            ExtractionProgress::failed($upload->id, 'The file could not be processed.');

            return;
        }

        $outcome->ok
            ? ExtractionProgress::done($upload->id, "{$outcome->rows} record(s) staged for review.")
            : ExtractionProgress::failed($upload->id, $outcome->message);
    }

    public function failed(\Throwable $exception): void
    {
        ExtractionProgress::failed($this->uploadId, 'The reading stopped unexpectedly. You can try again.');
    }
}

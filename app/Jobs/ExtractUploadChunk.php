<?php

namespace App\Jobs;

use App\Models\HgeDraft;
use App\Models\HgeUpload;
use App\Support\Hge\Extraction\ChunkRunner;
use App\Support\Hge\Extraction\ExtractionProgress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads one chunk of an uploaded list with AI and stages its rows (see
 * ChunkRunner). When pages remain it queues the next chunk by itself, so a long
 * list runs to the end with no clicking; a failed chunk stops the run and the
 * page offers "Continue" from where it stopped.
 *
 * Runs on the `hge` queue connection, whose retry_after is longer than this
 * job's time limit so a slow AI answer is never picked up twice. Start a worker
 * with `php artisan queue:work hge --queue=hge --timeout=320`.
 */
class ExtractUploadChunk implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $uploadId, public bool $continuing = false, public ?int $userId = null)
    {
        $this->onConnection(config('hge.queue.connection'));
        $this->onQueue('hge');
    }

    public function handle(ChunkRunner $runner): void
    {
        $upload = HgeUpload::find($this->uploadId);

        if ($upload === null) {
            ExtractionProgress::clear($this->uploadId);

            return;
        }

        ExtractionProgress::running($upload->id, 5, 'Preparing the document…');

        try {
            $outcome = $runner->run($upload, $this->continuing, microtime(true), $this->userId, fn (int $percent, string $label) => ExtractionProgress::running($upload->id, $percent, $label));
        } catch (\Throwable $e) {
            report($e);
            ExtractionProgress::failed($upload->id, 'The file could not be processed.');

            return;
        }

        if (! $outcome->ok) {
            ExtractionProgress::failed($upload->id, $outcome->message);

            return;
        }

        if ($outcome->hasMore) {
            ExtractionProgress::running($upload->id, 10 + (int) floor($outcome->through / $outcome->total * 85), "Pages 1–{$outcome->through} of {$outcome->total} read. Reading the rest…");
            self::dispatch($upload->id, true, $this->userId);

            return;
        }

        $staged = count(HgeDraft::where('upload_id', $upload->id)->value('rows') ?? []);
        ExtractionProgress::done($upload->id, "{$staged} record(s) staged for review.");
    }

    public function failed(\Throwable $exception): void
    {
        ExtractionProgress::failed($this->uploadId, 'The extraction stopped unexpectedly. You can continue from where it stopped.');
    }
}

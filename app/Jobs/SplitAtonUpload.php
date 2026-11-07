<?php

namespace App\Jobs;

use App\Models\AtonUpload;
use App\Support\Aton\PdfSplitter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Splits one uploaded certificate PDF in the background; a large file takes
 * minutes, far longer than a web request may run.
 */
class SplitAtonUpload implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public AtonUpload $upload) {}

    public function handle(PdfSplitter $splitter): void
    {
        $splitter->run($this->upload->fresh());
    }

    public function failed(\Throwable $exception): void
    {
        $this->upload->update(['status' => AtonUpload::FAILED, 'error_message' => mb_substr($exception->getMessage(), 0, 500), 'finished_at' => now()]);
    }
}

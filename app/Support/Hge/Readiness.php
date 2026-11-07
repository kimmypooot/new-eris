<?php

namespace App\Support\Hge;

use App\Models\HgeGraduate;
use App\Models\HgeRecycleItem;
use App\Models\HgeUpload;
use App\Support\Hge\Extraction\AiKeySlots;
use App\Support\Hge\Extraction\OcrTools;
use App\Support\Hge\Extraction\PdfTools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Whether this installation can run the HGE module for real: data imported,
 * files in place, a queue to run extractions, the tools and keys the readers
 * need. A failure stops the cutover; a warning is something to know about (an
 * optional tool, a leftover to tidy). Read-only apart from one small test file
 * written to and removed from the hge disk.
 */
class Readiness
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /**
     * @return list<array{check: string, status: string, detail: string}>
     */
    public function run(): array
    {
        return [
            $this->disk(),
            $this->data(),
            $this->uploadFiles(),
            $this->recycleFiles(),
            $this->queue(),
            $this->ghostscript(),
            $this->tesseract(),
            $this->aiKeys(),
            $this->people(),
            $this->applicationDates(),
            $this->stuckExtractions(),
            $this->environment(),
        ];
    }

    /**
     * @param  list<array{status: string}>  $checks
     */
    public static function ready(array $checks): bool
    {
        return collect($checks)->every(fn (array $check) => $check['status'] !== self::FAIL);
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function disk(): array
    {
        try {
            $disk = Storage::disk('hge');
            $disk->put('.ready-check', 'ok');
            $works = $disk->get('.ready-check') === 'ok';
            $disk->delete('.ready-check');
        } catch (\Throwable $e) {
            return $this->result('Private file storage (hge disk)', self::FAIL, 'Cannot write to it: '.$e->getMessage());
        }

        return $works
            ? $this->result('Private file storage (hge disk)', self::OK, 'Writable at '.config('filesystems.disks.hge.root'))
            : $this->result('Private file storage (hge disk)', self::FAIL, 'Written, but read back differently.');
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function data(): array
    {
        $graduates = HgeGraduate::query()->count();
        $schools = DB::table('hge_schools')->count();

        return $graduates > 0
            ? $this->result('Imported data', self::OK, number_format($graduates).' graduates, '.number_format($schools).' schools')
            : $this->result('Imported data', self::FAIL, 'No graduates yet. Run hge:import.');
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function uploadFiles(): array
    {
        $disk = Storage::disk('hge');
        $paths = HgeUpload::query()->pluck('path');
        $missing = $paths->reject(fn (string $path) => $disk->exists($path));

        if ($missing->isEmpty()) {
            return $this->result('Uploaded list files', self::OK, $paths->count().' of '.$paths->count().' files are on the disk');
        }

        return $this->result('Uploaded list files', self::FAIL, $missing->count().' of '.$paths->count().' are missing (for example '.$missing->first().'). Run hge:import-files with the old storage folder.');
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function recycleFiles(): array
    {
        $disk = Storage::disk('hge');
        $files = HgeRecycleItem::query()->whereNotNull('bin_file')->pluck('bin_file');
        $missing = $files->reject(fn (string $file) => $disk->exists("recycle_bin/{$file}"));

        return $missing->isEmpty()
            ? $this->result('Recycle bin files', self::OK, $files->count().' file(s) on the disk')
            : $this->result('Recycle bin files', self::WARN, $missing->count().' of '.$files->count().' are missing, so those items cannot be restored.');
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function queue(): array
    {
        $connection = config('hge.queue.connection');

        if ($connection === 'sync') {
            return $this->result('Extraction queue', self::WARN, 'Set to sync: extraction runs inside the web request, so a long list can time out. Use a worker in production.');
        }

        if (! config("queue.connections.{$connection}")) {
            return $this->result('Extraction queue', self::FAIL, "Queue connection \"{$connection}\" is not defined in config/queue.php.");
        }

        return $this->result('Extraction queue', self::OK, "Connection \"{$connection}\". A worker must be running: php artisan queue:work {$connection} --queue=hge --timeout=320");
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function ghostscript(): array
    {
        return app(PdfTools::class)->isAvailable()
            ? $this->result('Ghostscript', self::OK, 'Found. Long lists are read in pieces.')
            : $this->result('Ghostscript', self::WARN, 'Not found (set HGE_GHOSTSCRIPT_PATH). Without it PDFs cannot be counted or split, and scanned PDFs cannot be read by OCR.');
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function tesseract(): array
    {
        return app(OcrTools::class)->tesseractAvailable()
            ? $this->result('Tesseract (OCR)', self::OK, 'Found.')
            : $this->result('Tesseract (OCR)', self::WARN, 'Not found (set HGE_TESSERACT_PATH). The text/OCR fallback for scanned lists will not work.');
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function aiKeys(): array
    {
        $slots = AiKeySlots::all();
        $usable = AiKeySlots::usable();
        $soon = collect($slots)->where('expiry_state', 'soon')->pluck('slot')->all();
        $expired = collect($slots)->where('expiry_state', 'expired')->pluck('slot')->all();

        if ($usable === []) {
            return $this->result('AI keys', self::WARN, 'No usable key (set HGE_AI_KEY_n). AI reading is off; only the text/OCR fallback and Excel templates work.');
        }

        $note = ($expired ? ' Expired: slot '.implode(', ', $expired).'.' : '').($soon ? ' Expiring within a week: slot '.implode(', ', $soon).'.' : '');

        return $this->result('AI keys', $expired || $soon ? self::WARN : self::OK, count($usable).' usable ('.implode(', ', array_unique(array_column($usable, 'provider'))).').'.$note);
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function people(): array
    {
        $uploads = HgeUpload::query()->whereNull('uploaded_by')->count();
        $activity = DB::table('audit_logs')->where('subject_type', 'hge_legacy_activity')->whereNull('user_id')->count();

        if ($uploads === 0 && $activity === 0) {
            return $this->result('Who did what', self::OK, 'Every imported upload and activity entry is linked to an ERIS user.');
        }

        return $this->result('Who did what', self::WARN, "{$uploads} upload(s) and {$activity} activity entr".($activity === 1 ? 'y' : 'ies').' have no user. They get one when the person signs in through IMIS and hge:import is run again.');
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function applicationDates(): array
    {
        $invalid = ApplicationService::datedBeforeGraduation();

        return $invalid->isEmpty()
            ? $this->result('Application dates', self::OK, 'Every application is dated in or after its graduate\'s graduation year.')
            : $this->result('Application dates', self::WARN, $invalid->count().' application(s) are dated before the graduate graduated. See: php artisan hge:audit-application-dates');
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function stuckExtractions(): array
    {
        $pending = HgeUpload::query()->where('extraction_status', 'pending')->where('records_extracted', 0)->count();

        return $pending === 0
            ? $this->result('Extractions waiting', self::OK, 'No upload is waiting to be read.')
            : $this->result('Extractions waiting', self::WARN, "{$pending} upload(s) have no records yet (open them from School Records to extract, or check the worker).");
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function environment(): array
    {
        if (app()->environment('production') && config('app.debug')) {
            return $this->result('Environment', self::FAIL, 'APP_DEBUG is on in production; turn it off.');
        }

        return $this->result('Environment', self::OK, app()->environment().', debug '.(config('app.debug') ? 'on' : 'off'));
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function result(string $check, string $status, string $detail): array
    {
        return ['check' => $check, 'status' => $status, 'detail' => $detail];
    }
}

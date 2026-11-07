<?php

namespace App\Support\Hge;

use App\Enums\UploadStatus;
use App\Models\HgeDraft;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Takes in a school's Latin Honor list: a PDF or a JPG/PNG photo (read later
 * by the extractors) or an Excel template (already structured, so its rows are
 * staged at once). The file goes to the private `hge` disk under a name that
 * says school, year and upload number; a second list for the same school and
 * year is allowed only when the person confirms and becomes the next number,
 * never an overwrite.
 *
 * Every method returns an array with a `status`: success, duplicate (needs
 * confirmation), school_not_found (template only) or error.
 */
class UploadService
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /**
     * The stored file name: SCHOOL_CAMPUS_YEAR_1 for the first list, then
     * _dup01, _dup02 for the later ones so they stand out at a glance.
     */
    public static function storedFilename(string $schoolName, string $schoolYear, int $uploadNumber, string $campus = '', string $extension = 'pdf'): string
    {
        $name = trim(self::sanitize($schoolName).(self::sanitize($campus) !== '' ? '_'.self::sanitize($campus) : ''), '_');
        $suffix = $uploadNumber > 1 ? sprintf('dup%02d', $uploadNumber - 1) : (string) $uploadNumber;

        return "{$name}_".self::sanitize($schoolYear)."_{$suffix}.{$extension}";
    }

    /**
     * @return array<string, mixed>
     */
    public function storeList(UploadedFile $file, ?int $schoolId, string $schoolName, string $schoolYear, bool $confirmDuplicate, ?User $by): array
    {
        $extension = self::EXTENSIONS[$file->getMimeType()] ?? null;

        if ($extension === null) {
            return self::error('Only PDF, JPG/JPEG or PNG files are accepted.');
        }

        $school = $schoolId ? HgeSchool::find($schoolId) : $this->findOrCreateSchool($schoolName);

        if ($school === null) {
            return self::error('The selected school could not be found. Please refresh the page and try again.');
        }

        return $this->store($file, $school, $schoolYear, $extension, $confirmDuplicate, $by);
    }

    /**
     * Reads the template, finds its school (never creating one, so a typo
     * cannot make a duplicate school), stores it and stages its rows.
     *
     * @return array<string, mixed>
     */
    public function storeTemplate(UploadedFile $file, bool $confirmDuplicate, ?User $by): array
    {
        $grid = TemplateSheet::read($file->getRealPath());

        if ($grid === null) {
            return self::error('The file could not be read as an Excel (.xlsx) workbook.');
        }

        $parsed = TemplateSheet::parse($grid);

        if ($parsed['status'] !== 'success') {
            return $parsed;
        }

        $school = HgeSchool::query()
            ->whereRaw('UPPER(TRIM(school_name)) = ?', [mb_strtoupper(trim($parsed['school_name']))])
            ->whereRaw('UPPER(TRIM(campus)) = ?', [mb_strtoupper(trim($parsed['campus']))])
            ->first();

        if ($school === null) {
            $display = trim($parsed['school_name'].($parsed['campus'] !== '' ? '-'.$parsed['campus'] : ''));

            return ['status' => 'school_not_found', 'message' => "{$display} is not yet in School Management. Add it there first, then upload this template again."];
        }

        $result = $this->store($file, $school, $parsed['school_year'], 'xlsx', $confirmDuplicate, $by);

        if ($result['status'] !== 'success') {
            return $result;
        }

        /** @var HgeUpload $upload */
        $upload = $result['upload'];
        HgeDraft::updateOrCreate(['upload_id' => $upload->id], ['rows' => $parsed['rows'], 'saved_by' => $by?->id]);
        $upload->update(['extraction_status' => UploadStatus::Extracted]);

        return [...$result, 'rows' => count($parsed['rows'])];
    }

    /**
     * @return array<string, mixed>
     */
    private function store(UploadedFile $file, HgeSchool $school, string $schoolYear, string $extension, bool $confirmDuplicate, ?User $by): array
    {
        $existing = HgeUpload::query()->where('school_id', $school->id)->where('school_year', $schoolYear)->orderByDesc('upload_number')->first();

        if ($existing !== null && ! $confirmDuplicate) {
            return [
                'status' => 'duplicate',
                'message' => 'A Latin Honor list for this school and school year already exists.',
                'existing' => ['id' => $existing->id, 'original_filename' => $existing->original_filename, 'uploaded_at' => $existing->created_at?->toDateString(), 'records' => $existing->records_extracted],
            ];
        }

        $number = ((int) HgeUpload::query()->where('school_id', $school->id)->where('school_year', $schoolYear)->max('upload_number')) + 1;
        $stored = self::storedFilename($school->school_name, $schoolYear, $number, $school->campus, $extension);
        $path = ($extension === 'xlsx' ? 'templates/' : 'pdfs/').$stored;
        $disk = Storage::disk('hge');

        if ($disk->exists($path)) {
            return self::error('A file with this name already exists for a different school. Please contact an administrator.');
        }

        if ($disk->putFileAs(dirname($path), $file, $stored) === false) {
            return self::error('The file could not be saved. Please try again.');
        }

        try {
            $upload = HgeUpload::create([
                'school_id' => $school->id,
                'school_year' => $schoolYear,
                'original_filename' => $file->getClientOriginalName() ?: $stored,
                'stored_filename' => $stored,
                'path' => $path,
                'file_size' => $disk->size($path),
                'file_hash' => hash_file('sha256', $disk->path($path)),
                'uploaded_by' => $by?->id,
                'upload_number' => $number,
                'extraction_status' => UploadStatus::Pending,
            ]);
        } catch (QueryException $e) {
            $disk->delete($path);
            logger()->warning('HGE upload row could not be saved: '.$e->getMessage());

            return self::error('The record could not be saved. Please try again.');
        }

        return ['status' => 'success', 'message' => 'Latin Honor list uploaded.', 'upload' => $upload];
    }

    private function findOrCreateSchool(string $name): HgeSchool
    {
        $name = mb_strtoupper(trim($name));

        return HgeSchool::query()->whereRaw('UPPER(school_name) = ?', [$name])->orderBy('id')->first()
            ?? HgeSchool::create(['school_name' => $name, 'address' => '', 'campus' => '']);
    }

    private static function sanitize(string $value): string
    {
        return trim(preg_replace('/[^A-Z0-9]+/', '_', mb_strtoupper(trim($value))) ?? '', '_');
    }

    /**
     * @return array{status: 'error', message: string}
     */
    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}

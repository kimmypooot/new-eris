<?php

namespace App\Support\Hge;

use App\Enums\UploadStatus;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Moves an upload to another school: to another CAMPUS of the same school (a
 * list filed under the wrong campus) or to ANY other active school (filed under
 * the wrong school). The upload, its saved graduates and its recycle-bin
 * graduates change school; the extracted data and every application are
 * untouched. The stored file is renamed to carry the new school and campus.
 * The upload keeps its number unless the target already uses it for that school
 * year, then it takes the next free one.
 */
class UploadMover
{
    /**
     * The other active campuses of the same school.
     *
     * @return list<array{id: int, campus: string}>
     */
    public function campusesFor(HgeUpload $upload): array
    {
        $name = mb_strtoupper(trim($upload->school->school_name));

        return HgeSchool::query()
            ->where('status', 'active')->where('id', '<>', $upload->school_id)
            ->whereRaw('UPPER(TRIM(school_name)) = ?', [$name])
            ->orderBy('campus')->get()
            ->map(fn (HgeSchool $school) => ['id' => $school->id, 'campus' => $school->campus])->all();
    }

    /**
     * Every other active school, with how many lists it already has for the
     * upload's school year (the moved file then becomes one more list for that
     * year and shows as a possible duplicate) and the number it would get.
     *
     * @return list<array{id: int, display: string, same_year_uploads: int, next_number: int}>
     */
    public function targetsFor(HgeUpload $upload): array
    {
        return HgeSchool::query()
            ->where('status', 'active')->where('id', '<>', $upload->school_id)
            ->withCount(['uploads as same_year_uploads' => fn ($q) => $q->where('school_year', $upload->school_year)])
            ->orderBy('school_name')->orderBy('campus')->get()
            ->map(fn (HgeSchool $school) => [
                'id' => $school->id,
                'display' => trim($school->school_name.'-'.$school->campus, '-'),
                'same_year_uploads' => $school->same_year_uploads,
                'next_number' => $this->numberAt($upload, $school->id),
            ])->all();
    }

    /**
     * Moves to another campus of the same school.
     *
     * @return array{ok: true, from: string, to: string, records: int, file: ?string}|array{ok: false, error: string}
     */
    public function changeCampus(HgeUpload $upload, int $schoolId): array
    {
        if (! in_array($schoolId, array_column($this->campusesFor($upload), 'id'), true)) {
            return ['ok' => false, 'error' => 'That campus is not available. Choose another active campus of the same school.'];
        }

        return $this->move($upload, $schoolId);
    }

    /**
     * Moves to any other active school. An upload with a saved draft review is
     * refused: the draft belongs to the school it was read for.
     *
     * @return array{ok: true, from: string, to: string, records: int, file: ?string}|array{ok: false, error: string}
     */
    public function transfer(HgeUpload $upload, int $schoolId): array
    {
        if ($upload->extraction_status === UploadStatus::Draft) {
            return ['ok' => false, 'error' => 'This upload has a saved draft review. Finish the review (or save the records) before moving it to another school.'];
        }

        if (! in_array($schoolId, array_column($this->targetsFor($upload), 'id'), true)) {
            return ['ok' => false, 'error' => 'That school is not available. Choose another active school.'];
        }

        return $this->move($upload, $schoolId);
    }

    /**
     * @return array{ok: true, from: string, to: string, records: int, file: ?string}|array{ok: false, error: string}
     */
    private function move(HgeUpload $upload, int $schoolId): array
    {
        $from = $upload->school;
        $to = HgeSchool::findOrFail($schoolId);
        $disk = Storage::disk('hge');
        $number = $this->numberAt($upload, $schoolId);
        $newName = UploadService::storedFilename($to->school_name, $upload->school_year, $number, $to->campus, pathinfo($upload->stored_filename, PATHINFO_EXTENSION) ?: 'pdf');
        $oldPath = $upload->path;
        $newPath = dirname($oldPath).'/'.$newName;
        $rename = $newName !== $upload->stored_filename && $disk->exists($oldPath);

        if ($rename && $disk->exists($newPath)) {
            return ['ok' => false, 'error' => "A file named {$newName} already exists. Please contact an administrator."];
        }

        $rename && $disk->move($oldPath, $newPath);

        try {
            $records = DB::transaction(function () use ($upload, $schoolId, $number, $newName, $newPath, $rename) {
                // The names follow the move only when the file itself did (no file, nothing to rename).
                $upload->update(['school_id' => $schoolId, 'upload_number' => $number, ...($rename ? ['stored_filename' => $newName, 'path' => $newPath] : [])]);
                HgeRecycledGraduate::where('upload_id', $upload->id)->update(['school_id' => $schoolId]);

                return $upload->graduates()->update(['school_id' => $schoolId]);
            });
        } catch (\Throwable $e) {
            $rename && $disk->move($newPath, $oldPath);
            report($e);

            return ['ok' => false, 'error' => 'The upload could not be moved. Please try again.'];
        }

        return [
            'ok' => true,
            'from' => trim($from->school_name.'-'.$from->campus, '-'),
            'to' => trim($to->school_name.'-'.$to->campus, '-'),
            'records' => $records,
            'file' => $rename ? $newName : null,
        ];
    }

    /**
     * The upload's own number at the target school, or the next free one when the target already uses it.
     */
    private function numberAt(HgeUpload $upload, int $schoolId): int
    {
        $taken = HgeUpload::query()->where('school_id', $schoolId)->where('school_year', $upload->school_year);

        return (clone $taken)->where('upload_number', $upload->upload_number)->exists() ? ((int) $taken->max('upload_number')) + 1 : $upload->upload_number;
    }
}

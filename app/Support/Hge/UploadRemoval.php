<?php

namespace App\Support\Hge;

use App\Models\HgeDraft;
use App\Models\HgeGraduate;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes an upload that has no records. Nothing is destroyed: the upload, its
 * draft and any graduate rows still attached go to the recycle bin as a
 * snapshot, and its file is MOVED into the bin's folder (not deleted), so the
 * whole thing can be restored. Only "delete permanently" removes it for good.
 */
class UploadRemoval
{
    /**
     * @return array{ok: true, label: string}|array{ok: false, message: string}
     */
    public function remove(HgeUpload $upload, ?User $by): array
    {
        if ($upload->records_extracted > 0) {
            return ['ok' => false, 'message' => 'This upload has extracted records and cannot be removed.'];
        }

        $disk = Storage::disk('hge');
        $binFile = null;

        if ($disk->exists($upload->path)) {
            $binFile = "{$upload->id}_".now()->format('YmdHis').'_'.$upload->stored_filename;
            $disk->move($upload->path, "recycle_bin/{$binFile}");
        }

        try {
            DB::transaction(function () use ($upload, $by, $binFile) {
                $upload->load('school');
                $draft = HgeDraft::where('upload_id', $upload->id)->first();

                foreach (HgeGraduate::where('upload_id', $upload->id)->get() as $graduate) {
                    RecycleBin::archiveGraduate($graduate, $by, 'Upload removed.', 'manual');
                }

                RecycleBin::archiveItem(
                    'upload',
                    $upload->id,
                    $upload->original_filename,
                    trim($upload->school->school_name.'-'.$upload->school->campus, '-').' · SY '.$upload->school_year.' · Upload #'.$upload->upload_number,
                    ['upload' => $upload->getAttributes(), 'draft' => $draft?->getAttributes()],
                    $by,
                    'Upload removed.',
                    $binFile,
                );

                HgeGraduate::where('upload_id', $upload->id)->delete();
                $draft?->delete();
                $upload->delete();
            });
        } catch (\Throwable $e) {
            if ($binFile !== null) {
                $disk->move("recycle_bin/{$binFile}", $upload->path);
            }

            report($e);

            return ['ok' => false, 'message' => 'The upload could not be removed. Please try again.'];
        }

        return ['ok' => true, 'label' => $upload->original_filename];
    }
}

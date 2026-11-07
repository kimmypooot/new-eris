<?php

namespace App\Support\Hge;

use App\Enums\UploadStatus;
use App\Models\HgeApplication;
use App\Models\HgeDraft;
use App\Models\HgeGraduate;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The review of an upload's rows, from the draft that holds them to the saved
 * records they become.
 *
 * Rows live in the browser while they are being reviewed and come here whole:
 * as a draft (kept apart from the official records, resumable) or as the final
 * save. Saving reconciles the rows against what is already saved for the upload,
 * by id, so one function covers a first save and a later correction: a row with
 * an id of this upload is updated in place, a row without one is added, and a
 * saved record the rows no longer include is removed (to the recycle bin, with
 * the reason given for it). A record with a filed application is never removed
 * and, when it arrives `locked`, never changed.
 */
class ReviewSaver
{
    private const DEFAULT_REMOVAL_REASON = 'Removed during review of saved records.';

    /**
     * The rows to start a review from: the saved draft, else (for an upload already
     * reviewed) the saved records themselves, else nothing.
     *
     * @return array{rows: list<array<string, mixed>>, removals: list<array<string, mixed>>, source: 'draft'|'saved'|null, resumed_at: ?string}
     */
    public function load(HgeUpload $upload): array
    {
        $draft = HgeDraft::where('upload_id', $upload->id)->first();

        if ($draft !== null) {
            return ['rows' => $draft->rows, 'removals' => $draft->removals ?? [], 'source' => 'draft', 'resumed_at' => $draft->updated_at?->toIso8601String()];
        }

        if ($upload->extraction_status === UploadStatus::Reviewed) {
            $rows = HgeGraduate::query()->where('upload_id', $upload->id)->orderBy('graduate_name')->get()->map(fn (HgeGraduate $graduate) => [
                'id' => $graduate->id,
                'graduate_name' => $graduate->graduate_name,
                'course' => $graduate->course,
                'latin_honor' => $graduate->latin_honor->value,
                'graduation_date' => $graduate->graduation_date?->toDateString(),
                'graduation_year' => $graduate->graduation_year,
                'source' => $graduate->source?->value,
            ])->all();

            return ['rows' => $rows, 'removals' => [], 'source' => 'saved', 'resumed_at' => null];
        }

        return ['rows' => [], 'removals' => [], 'source' => null, 'resumed_at' => null];
    }

    /**
     * Keeps the review as a draft: out of the official records until it is saved.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $removals
     */
    public function saveDraft(HgeUpload $upload, array $rows, array $removals, ?User $by): void
    {
        DB::transaction(function () use ($upload, $rows, $removals, $by) {
            HgeDraft::updateOrCreate(['upload_id' => $upload->id], ['rows' => $rows, 'removals' => $removals, 'saved_by' => $by?->id]);
            $upload->update(['extraction_status' => UploadStatus::Draft]);
            // Touch so "last saved" moves even when nothing else about the upload changed.
            $upload->touch();
        });
    }

    /**
     * Saves the reviewed rows as the upload's records.
     *
     * @param  list<array<string, mixed>>  $rows  already cleaned (StagedRows::clean)
     * @param  list<array{id?: int|null, name?: string, reason?: string}>  $removals  why rows were taken out
     * @return array{ok: true, saved: int, added: int, updated: int, removed: int}|array{ok: false, message: string}
     */
    public function save(HgeUpload $upload, array $rows, array $removals, ?User $by): array
    {
        if ($rows === []) {
            return ['ok' => false, 'message' => 'There are no records to save.'];
        }

        if (($incomplete = StagedRows::incomplete($rows)) !== []) {
            return ['ok' => false, 'message' => 'Record(s) '.implode(', ', $incomplete).' are incomplete. Please fix them before saving.'];
        }

        $reasons = collect($removals)->filter(fn ($removal) => ! empty($removal['id']) && ! empty($removal['reason']))->pluck('reason', 'id');

        try {
            return DB::transaction(function () use ($upload, $rows, $reasons, $by) {
                $existing = HgeGraduate::query()->where('upload_id', $upload->id)->get()->keyBy('id');
                $applied = HgeApplication::query()->whereIn('graduate_id', $existing->keys())->pluck('graduate_id')->flip();
                $kept = [];
                $added = 0;
                $updated = 0;

                foreach ($rows as $row) {
                    $graduate = isset($row['id']) ? $existing->get($row['id']) : null;

                    // A locked record with a filed application stays exactly as saved.
                    if ($graduate !== null && ! empty($row['locked']) && $applied->has($graduate->id)) {
                        $kept[] = $graduate->id;

                        continue;
                    }

                    $fields = [
                        'graduate_name' => $row['graduate_name'],
                        'course' => $row['course'] ?? '',
                        'latin_honor' => $row['latin_honor'],
                        'graduation_date' => $row['graduation_date'],
                        'graduation_year' => $row['graduation_year'],
                        'source' => $row['source'] ?? null,
                    ];

                    if ($graduate !== null) {
                        $graduate->update($fields);
                        $kept[] = $graduate->id;
                        $updated++;
                    } else {
                        $kept[] = HgeGraduate::create([...$fields, 'upload_id' => $upload->id, 'school_id' => $upload->school_id])->id;
                        $added++;
                    }
                }

                $removedIds = $existing->keys()->diff($kept);
                $blocked = $removedIds->filter(fn (int $id) => $applied->has($id));

                if ($blocked->isNotEmpty()) {
                    $names = $existing->only($blocked->all())->pluck('graduate_name')->take(5)->implode('; ');

                    throw new \DomainException("These records have a filed application and cannot be removed: {$names}.");
                }

                foreach ($removedIds as $id) {
                    RecycleBin::archiveGraduate($existing[$id], $by, (string) ($reasons[$id] ?? self::DEFAULT_REMOVAL_REASON), 'review_edit');
                    $existing[$id]->delete();
                }

                HgeDraft::where('upload_id', $upload->id)->delete();
                $upload->update(['extraction_status' => UploadStatus::Reviewed, 'records_extracted' => count($rows)]);

                return ['ok' => true, 'saved' => count($rows), 'added' => $added, 'updated' => $updated, 'removed' => $removedIds->count()];
            });
        } catch (\DomainException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}

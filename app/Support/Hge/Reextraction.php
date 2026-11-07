<?php

namespace App\Support\Hge;

use App\Models\HgeGraduate;
use App\Models\HgeUpload;

/**
 * What to stage after reading an upload AGAIN whose records are already saved
 * (an earlier OCR reading was unclear, say), so that a re-extraction never
 * harms a record that has a filed application:
 *
 * - every saved record with a filed application is carried into the review as
 *   a locked row (same id and data, `applied_on` set), once per run;
 * - a newly read row with the same name as one of those is dropped: the
 *   applied record prevails, so the new copy would only be a duplicate;
 * - a newly read row with the same name as a saved record without an
 *   application takes over that record's id, so saving updates it in place.
 *   Saved records the new reading does not reproduce are removed when the
 *   review is saved (into the recycle bin, so they can be restored).
 *
 * Nothing is written here, and nothing changes in the saved records until the
 * review is saved. An upload with no saved records gets its new rows unchanged.
 */
class Reextraction
{
    /**
     * @param  list<array<string, mixed>>  $newRows  freshly read rows (no ids)
     * @param  list<array<string, mixed>>  $alreadyStaged  rows staged by earlier chunks of this run (their ids are taken)
     * @param  bool  $addLocked  true for the first chunk only, so the locked rows are not added once per chunk
     * @return array{rows: list<array<string, mixed>>, kept: int, skipped: int}
     */
    public static function merge(HgeUpload $upload, array $newRows, array $alreadyStaged = [], bool $addLocked = true): array
    {
        $saved = HgeGraduate::query()->where('upload_id', $upload->id)->with('application')->orderBy('id')->get();

        if ($saved->isEmpty()) {
            return ['rows' => $newRows, 'kept' => 0, 'skipped' => 0];
        }

        $taken = collect($alreadyStaged)->pluck('id')->filter()->flip();
        $locked = [];
        $taggedKeys = [];
        $untaggedIdsByKey = [];

        foreach ($saved as $record) {
            $key = DuplicateNames::key($record->graduate_name);

            if ($record->application !== null) {
                $taggedKeys[$key] = true;
                $locked[] = [
                    'id' => $record->id,
                    'graduate_name' => $record->graduate_name,
                    'course' => $record->course,
                    'latin_honor' => $record->latin_honor->value,
                    'graduation_date' => $record->graduation_date?->toDateString(),
                    'graduation_year' => $record->graduation_year,
                    'source' => $record->source?->value,
                    'locked' => true,
                    'applied_on' => $record->application->application_date->toDateString(),
                ];
            } elseif (! $taken->has($record->id)) {
                $untaggedIdsByKey[$key][] = $record->id;
            }
        }

        $kept = [];
        $skipped = 0;

        foreach ($newRows as $row) {
            $key = DuplicateNames::key((string) $row['graduate_name']);

            if (isset($taggedKeys[$key])) {
                $skipped++;

                continue;
            }

            if (! empty($untaggedIdsByKey[$key])) {
                $row['id'] = array_shift($untaggedIdsByKey[$key]);
            }

            $kept[] = $row;
        }

        return ['rows' => $addLocked ? [...$locked, ...$kept] : $kept, 'kept' => count($locked), 'skipped' => $skipped];
    }
}

<?php

namespace App\Support\Hge;

use App\Models\HgeDuplicateFinding;
use App\Models\HgeGraduate;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Duplicates between a review and what is already saved, decided by NAME alone
 * (see DuplicateNames). A saved copy that already has a filed application
 * prevails: it is listed first, and the review copy is the one to drop.
 */
class DuplicateFinder
{
    /**
     * Every group of saved records that share a name, at any school and year
     * (the copies are often on two campuses' lists). Each group lists its keeper
     * first: a copy with a filed application prevails, otherwise the oldest.
     * The school and year filters only choose which groups to show: a group is
     * kept when at least one copy is at that school or in that year, and it is
     * still listed with all of its copies.
     *
     * @return list<array{key: string, members: list<array<string, mixed>>}>
     */
    public function savedGroups(?int $schoolId = null, ?int $year = null): array
    {
        $rows = DB::table('hge_graduates as g')
            ->join('hge_schools as s', 's.id', '=', 'g.school_id')
            ->join('hge_uploads as u', 'u.id', '=', 'g.upload_id')
            ->leftJoin('hge_applications as a', 'a.graduate_id', '=', 'g.id')
            ->orderBy('g.id')
            ->get(['g.id', 'g.upload_id', 'g.school_id', 'g.graduate_name', 'g.course', 'g.latin_honor', 'g.graduation_date', 'g.graduation_year', 's.school_name', 's.campus', 'u.original_filename', 'u.stored_filename', 'u.upload_number', 'a.id as application_id', 'a.application_date']);

        $buckets = [];

        foreach ($rows as $row) {
            if (! DuplicateNames::isBlank($row->graduate_name)) {
                $buckets[DuplicateNames::key($row->graduate_name)][] = [
                    'id' => $row->id,
                    'upload_id' => $row->upload_id,
                    'school_id' => $row->school_id,
                    'graduate_name' => $row->graduate_name,
                    'course' => $row->course,
                    'latin_honor' => $row->latin_honor,
                    'graduation_date' => $row->graduation_date,
                    'graduation_year' => (int) $row->graduation_year,
                    'school' => trim($row->school_name.'-'.trim((string) $row->campus), '-'),
                    'original_filename' => $row->original_filename,
                    'upload_number' => $row->upload_number,
                    // The marker a later list for the same school and year carries (DUP01, DUP02, ...).
                    'dup_tag' => preg_match('/_dup(\d{2,})\.[A-Za-z0-9]+$/', $row->stored_filename, $tag) === 1 ? 'DUP'.$tag[1] : null,
                    'has_applied' => $row->application_id !== null,
                    'applied_on' => $row->application_date,
                ];
            }
        }

        $groups = [];

        foreach ($buckets as $key => $members) {
            if (count($members) < 2) {
                continue;
            }

            usort($members, fn (array $a, array $b) => [$b['has_applied'], $a['id']] <=> [$a['has_applied'], $b['id']]);

            $shown = $schoolId === null && $year === null || collect($members)->contains(fn (array $member) => ($schoolId === null || $member['school_id'] === $schoolId) && ($year === null || $member['graduation_year'] === $year));

            if ($shown) {
                $groups[] = ['key' => (string) $key, 'members' => $members];
            }
        }

        usort($groups, fn (array $a, array $b) => strcmp($a['members'][0]['graduate_name'], $b['members'][0]['graduate_name']));

        return $groups;
    }

    /**
     * Moves the chosen duplicate copies to the recycle bin. The groups are worked
     * out again here (never trusting the browser's idea of what is a duplicate), at
     * least one copy of each name always stays, and a copy with a filed application
     * is never removed.
     *
     * @param  list<int>  $graduateIds
     * @return array{removed: int, skipped: list<string>}
     */
    public function removeCopies(array $graduateIds, ?User $by, string $reason, GraduateRemoval $removal): array
    {
        $graduateIds = array_values(array_unique(array_filter(array_map('intval', $graduateIds))));
        $removed = 0;
        $skipped = [];
        $handled = [];

        foreach ($this->savedGroups() as $group) {
            $memberIds = array_column($group['members'], 'id');
            $selected = array_values(array_intersect($memberIds, $graduateIds));

            if ($selected === []) {
                continue;
            }

            $handled = [...$handled, ...$selected];
            $name = $group['members'][0]['graduate_name'];

            if (count($selected) >= count($memberIds)) {
                $skipped[] = "{$name}: at least one copy must be kept.";

                continue;
            }

            foreach ($selected as $id) {
                $result = $removal->remove(HgeGraduate::findOrFail($id), $by, $reason, 'duplicate_cleanup');
                $result['ok'] ? $removed++ : $skipped[] = "{$name}: {$result['error']}";
            }
        }

        foreach (array_diff($graduateIds, $handled) as $id) {
            $skipped[] = "Record #{$id} is no longer part of a duplicate group.";
        }

        return ['removed' => $removed, 'skipped' => $skipped];
    }

    /**
     * The records saved under OTHER uploads, grouped by name key, applied copies first
     * and then oldest first; at most `$perKey` per name.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function savedByName(int $excludeUploadId, int $perKey = 5): array
    {
        $rows = DB::table('hge_graduates as g')
            ->join('hge_uploads as u', 'u.id', '=', 'g.upload_id')
            ->leftJoin('hge_schools as s', 's.id', '=', 'g.school_id')
            ->leftJoin('hge_applications as a', 'a.graduate_id', '=', 'g.id')
            ->where('g.upload_id', '<>', $excludeUploadId)
            ->orderByRaw('(a.id IS NOT NULL) DESC')
            ->orderBy('g.id')
            ->get(['g.graduate_name', 'g.course', 'g.latin_honor', 'g.graduation_year', 's.school_name', 's.campus', 'u.original_filename', 'u.created_at as uploaded_at', 'a.id as application_id', 'a.application_date']);

        $byKey = [];

        foreach ($rows as $row) {
            if (DuplicateNames::isBlank($row->graduate_name)) {
                continue;
            }

            $key = DuplicateNames::key($row->graduate_name);

            if (count($byKey[$key] ?? []) >= $perKey) {
                continue;
            }

            $byKey[$key][] = [
                'graduate_name' => $row->graduate_name,
                'course' => $row->course,
                'latin_honor' => $row->latin_honor,
                'graduation_year' => (int) $row->graduation_year,
                'school' => $row->school_name === null ? '' : trim($row->school_name.'-'.trim((string) $row->campus), '-'),
                'original_filename' => $row->original_filename,
                'uploaded_at' => substr((string) $row->uploaded_at, 0, 10),
                'has_applied' => $row->application_id !== null,
                'applied_on' => $row->application_date,
            ];
        }

        return $byKey;
    }

    /**
     * The first match of each review row among the saved records, for the badge on the row.
     * `exact` says the course matches too, which makes it a likely rather than a possible duplicate.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, list<array<string, mixed>>>  $savedByName
     * @return array<int, array<string, mixed>> by row index
     */
    public function badges(array $rows, array $savedByName): array
    {
        $badges = [];

        foreach ($rows as $index => $row) {
            $name = (string) ($row['graduate_name'] ?? '');

            if (DuplicateNames::isBlank($name) || ! isset($savedByName[DuplicateNames::key($name)])) {
                continue;
            }

            $match = $savedByName[DuplicateNames::key($name)][0];
            $badges[$index] = [...$match, 'exact' => DuplicateNames::key((string) ($row['course'] ?? '')) === DuplicateNames::key($match['course'])];
        }

        return $badges;
    }

    /**
     * Names that appear twice in the review, or that are already saved elsewhere.
     * A group is shown even when only the review has the copies, so they can still be saved.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, list<array<string, mixed>>>  $savedByName
     * @return list<array{name: string, staged: list<array<string, mixed>>, saved: list<array<string, mixed>>}>
     */
    public function groups(array $rows, array $savedByName): array
    {
        $buckets = [];

        foreach ($rows as $index => $row) {
            $name = (string) ($row['graduate_name'] ?? '');

            if (DuplicateNames::isBlank($name)) {
                continue;
            }

            $buckets[DuplicateNames::key($name)][] = [
                'row_index' => $index,
                'row_number' => $index + 1,
                'name' => $name,
                'course' => (string) ($row['course'] ?? ''),
                'latin_honor' => (string) ($row['latin_honor'] ?? ''),
                'graduation_year' => (string) ($row['graduation_year'] ?? ''),
                'locked' => ! empty($row['locked']),
            ];
        }

        $groups = [];

        foreach ($buckets as $key => $staged) {
            $saved = $savedByName[$key] ?? [];

            if (count($staged) < 2 && $saved === []) {
                continue;
            }

            $groups[] = ['name' => $staged[0]['name'], 'staged' => $staged, 'saved' => $saved];
        }

        return $groups;
    }

    /**
     * Records each chosen review row as a confirmed duplicate of the first record saved under
     * the same name in ANOTHER upload (its original), all in one transaction. A row with no
     * original (a copy inside the same list) is only counted. The rows themselves are removed
     * by the caller; the original then shows "Duplicate found" in Look-Up.
     *
     * @param  list<array<string, mixed>>  $rows  the rows the administrator chose
     * @return array{tagged: int, untagged: int, originals: int}
     */
    public function recordFindings(HgeUpload $upload, array $rows, ?User $by): array
    {
        $originals = HgeGraduate::query()->where('upload_id', '<>', $upload->id)->orderBy('id')->get(['id', 'graduate_name'])
            ->reject(fn (HgeGraduate $graduate) => DuplicateNames::isBlank($graduate->graduate_name))
            ->unique(fn (HgeGraduate $graduate) => DuplicateNames::key($graduate->graduate_name))
            ->keyBy(fn (HgeGraduate $graduate) => DuplicateNames::key($graduate->graduate_name));

        $school = trim($upload->school->school_name.'-'.$upload->school->campus, '-');
        $tagged = 0;
        $untagged = 0;
        $taggedOriginals = [];

        DB::transaction(function () use ($rows, $originals, $upload, $school, $by, &$tagged, &$untagged, &$taggedOriginals) {
            foreach ($rows as $row) {
                $original = DuplicateNames::isBlank((string) ($row['graduate_name'] ?? '')) ? null : $originals->get(DuplicateNames::key($row['graduate_name']));

                if ($original === null) {
                    $untagged++;

                    continue;
                }

                HgeDuplicateFinding::create([
                    'original_graduate_id' => $original->id,
                    'upload_id' => $upload->id,
                    'duplicate_name' => $row['graduate_name'],
                    'school' => $school,
                    'course' => (string) ($row['course'] ?? ''),
                    'latin_honor' => (string) ($row['latin_honor'] ?? ''),
                    'graduation_year' => ($row['graduation_year'] ?? 0) ? (int) $row['graduation_year'] : null,
                    'graduation_date' => $row['graduation_date'] ?? null,
                    'source_filename' => $upload->original_filename,
                    'confirmed_by' => $by?->id,
                    'found_at' => now(),
                ]);
                $tagged++;
                $taggedOriginals[$original->id] = true;
            }
        });

        return ['tagged' => $tagged, 'untagged' => $untagged, 'originals' => count($taggedOriginals)];
    }

    /**
     * What the details dialog shows for a saved record with confirmed duplicates: the original
     * and every duplicate found against it, newest first. Null if there are none.
     *
     * @return array{name: string, original: array<string, mixed>, findings: list<array<string, mixed>>}|null
     */
    public function details(int $graduateId): ?array
    {
        $original = HgeGraduate::query()->with(['school', 'upload'])->find($graduateId);
        $findings = HgeDuplicateFinding::query()->where('original_graduate_id', $graduateId)->orderByDesc('found_at')->orderByDesc('id')->get();

        if ($original === null || $findings->isEmpty()) {
            return null;
        }

        return [
            'name' => $original->graduate_name,
            'original' => [
                'school' => trim($original->school->school_name.'-'.$original->school->campus, '-'),
                'course' => $original->course,
                'latin_honor' => $original->latin_honor->value,
                'graduation_date' => $original->graduation_date?->toDateString(),
                'graduation_year' => $original->graduation_year,
                'filename' => $original->upload->original_filename,
            ],
            'findings' => $findings->map(fn (HgeDuplicateFinding $finding) => [
                'school' => $finding->school,
                'course' => $finding->course,
                'latin_honor' => $finding->latin_honor,
                'graduation_date' => $finding->graduation_date?->toDateString(),
                'graduation_year' => $finding->graduation_year,
                'filename' => $finding->source_filename,
                'found_at' => $finding->found_at?->toDateTimeString(),
            ])->all(),
        ];
    }
}

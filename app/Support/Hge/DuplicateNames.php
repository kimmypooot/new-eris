<?php

namespace App\Support\Hge;

use Illuminate\Support\Facades\DB;

/**
 * HGE decides duplicates by NAME alone: after case, spacing and punctuation
 * are normalised, the same name on any school's list, in any year, is the
 * same person. Course, school, year, honor and date are deliberately not part
 * of the key (the same person is on two campuses' lists, courses are written
 * many ways, and OCR drops dates).
 */
class DuplicateNames
{
    /**
     * The comparison key of a graduate name: dots and commas become spaces,
     * runs of spaces collapse, upper case.
     */
    public static function key(string $name): string
    {
        $name = str_replace(['.', ','], ' ', $name);

        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
    }

    /**
     * The strict "exact copy" key: school, year, honor, name AND course all match.
     * Used where merging two schools' records would file an application against
     * the wrong one (the bulk filing), unlike the name-only key above.
     */
    public static function exactCopyKey(int $schoolId, int $year, string $honor, string $name, string $course): string
    {
        return implode('|', [$schoolId, $year, $honor, self::key($name), self::key($course)]);
    }

    /**
     * A name with no letters or digits left once punctuation is stripped is
     * no name at all, so it is never matched against another.
     */
    public static function isBlank(string $name): bool
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $name) === '';
    }

    /**
     * Which of the given graduate ids share their name with another saved
     * record (at any school): one lean scan of every saved name.
     *
     * @param  list<int>  $graduateIds
     * @return list<int>
     */
    public static function flag(array $graduateIds): array
    {
        $graduateIds = array_values(array_unique(array_map('intval', $graduateIds)));

        if ($graduateIds === []) {
            return [];
        }

        $keysById = [];
        $perKey = [];

        foreach (DB::table('hge_graduates')->select('id', 'graduate_name')->cursor() as $row) {
            $key = self::key($row->graduate_name);
            $keysById[$row->id] = $key;
            $perKey[$key] = ($perKey[$key] ?? 0) + 1;
        }

        return array_values(array_filter(
            $graduateIds,
            fn (int $id) => isset($keysById[$id]) && $perKey[$keysById[$id]] > 1,
        ));
    }
}

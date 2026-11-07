<?php

namespace App\Support\Hge\Bulk;

use App\Support\Hge\ApplicationService;
use App\Support\Hge\DuplicateNames;
use Illuminate\Support\Facades\DB;

/**
 * Matches the people of an applicant sheet to saved graduates, and sorts them
 * into what can be filed with confidence and what needs a person to look.
 *
 * Saved names are free text in many shapes (`LAST, FIRST M.`, `First M. Last`,
 * honorifics, stray GWA figures, Ñ), so matching is by TOKENS: every token of
 * the person's last and first name must appear in the saved name, and whatever
 * is left over must be explained by the middle name (a whole word, or an
 * initial). Every saved graduate is tokenised once into an inverted index, so
 * thousands of rows match without scanning the table each time.
 *
 * A match is:
 * - confident: exactly one saved record fits (or several that are the same
 *   person duplicated in the system: same school, year, honor, name and course),
 * - loose: the saved record has no middle name to confirm it while the file has one,
 * - ambiguous: several different records fit,
 * - claimed: one saved record is the confident match of two different people,
 * - not found: nobody saved fits. Most rows legitimately end here: the source
 *   list is the whole HGE applicant table, not only Latin Honor graduates.
 */
class BulkMatcher
{
    private const REASONS = [
        'loose' => 'Loose match: the saved record has no middle name to confirm it.',
        'ambiguous' => 'Ambiguous: more than one saved record fits this person.',
        'claimed' => 'Conflict: the same saved record fits more than one person in the file.',
    ];

    /**
     * Every saved graduate, tokenised, with an inverted token index.
     *
     * @return array{rows: array<int, array<string, mixed>>, index: array<string, list<int>>}
     */
    public function loadIndex(): array
    {
        $rows = [];
        $index = [];

        $query = DB::table('hge_graduates as g')
            ->leftJoin('hge_applications as a', 'a.graduate_id', '=', 'g.id')
            ->leftJoin('hge_schools as s', 's.id', '=', 'g.school_id')
            ->select(['g.id', 'g.graduate_name', 'g.school_id', 'g.course', 'g.latin_honor', 'g.graduation_year', 'g.graduation_date', 'a.id as application_id', 'a.approved_at', 's.school_name', 's.campus']);

        foreach ($query->cursor() as $row) {
            $parsed = BulkParser::nameTokens($row->graduate_name);
            $rows[$row->id] = [
                'name' => $row->graduate_name,
                'school' => trim(($row->school_name ?? '').'-'.trim((string) $row->campus), '-'),
                'year' => (string) $row->graduation_year,
                'grad_year' => $row->graduation_date !== null ? (int) substr($row->graduation_date, 0, 4) : (int) $row->graduation_year,
                'tokens' => $parsed['tokens'],
                'ext' => $parsed['ext'],
                'applied' => $row->application_id !== null,
                'approved' => $row->approved_at !== null,
                'group_key' => DuplicateNames::exactCopyKey((int) $row->school_id, (int) $row->graduation_year, $row->latin_honor, $row->graduate_name, $row->course),
            ];

            foreach (array_unique($parsed['tokens']) as $token) {
                $index[$token][] = $row->id;
            }
        }

        return ['rows' => $rows, 'index' => $index];
    }

    /**
     * Does a saved name plausibly belong to this person? 'high' when what is left over is fully
     * explained (or nobody has a middle name), 'medium' when the saved record simply has no middle
     * name while the file does, null when it does not match.
     *
     * @param  array<string, mixed>  $person
     * @param  list<string>  $savedTokens
     */
    public static function candidateLevel(array $person, array $savedTokens): ?string
    {
        $last = BulkParser::nameTokens($person['last'])['tokens'];
        $first = BulkParser::nameTokens($person['first'])['tokens'];
        $middle = $person['middle'] === '' ? [] : BulkParser::nameTokens($person['middle'])['tokens'];
        $must = [...$last, ...$first];

        if ($must === []) {
            return null;
        }

        $hasMiddle = $middle !== [] || $person['mi'] !== '';
        $remaining = $savedTokens;

        foreach ($must as $token) {
            $at = array_search($token, $remaining, true);

            if ($at === false) {
                return null;
            }

            unset($remaining[$at]);
        }

        $remaining = array_values($remaining);

        if ($remaining === []) {
            return $hasMiddle ? 'medium' : 'high';
        }

        if (! $hasMiddle) {
            return null;
        }

        $initials = array_map(fn (string $token) => $token[0], $middle);

        foreach ($remaining as $token) {
            $isWord = in_array($token, $middle, true);
            $isInitial = strlen($token) === 1 && ($token === $person['mi'] || in_array($token, $initials, true));

            if (! $isWord && ! $isInitial) {
                return null;
            }
        }

        return 'high';
    }

    /**
     * The keeper among candidates that are the same person duplicated in the system, else null.
     *
     * @param  list<int>  $ids
     * @param  array{rows: array<int, array<string, mixed>>}  $db
     */
    public static function collapseDuplicates(array $ids, array $db): ?int
    {
        if (count(array_unique(array_map(fn (int $id) => $db['rows'][$id]['group_key'], $ids))) !== 1) {
            return null;
        }

        usort($ids, fn (int $a, int $b) => [$db['rows'][$b]['applied'], $a] <=> [$db['rows'][$a]['applied'], $b]);

        return $ids[0];
    }

    /**
     * @param  array<string, mixed>  $person
     * @param  array{rows: array<int, array<string, mixed>>, index: array<string, list<int>>}  $db
     * @return array{status: 'confident'|'loose'|'ambiguous'|'not_found', graduate_id: int|null, candidates: list<int>}
     */
    public static function matchPerson(array $person, array $db): array
    {
        $candidateIds = null;

        foreach (array_unique([...BulkParser::nameTokens($person['last'])['tokens'], ...BulkParser::nameTokens($person['first'])['tokens']]) as $token) {
            $ids = $db['index'][$token] ?? [];
            $candidateIds = $candidateIds === null ? $ids : array_values(array_intersect($candidateIds, $ids));

            if ($candidateIds === []) {
                break;
            }
        }

        $high = [];
        $medium = [];

        foreach ($candidateIds ?? [] as $id) {
            match (self::candidateLevel($person, $db['rows'][$id]['tokens'])) {
                'high' => $high[] = $id,
                'medium' => $medium[] = $id,
                default => null,
            };
        }

        if ($high !== []) {
            if (count($high) === 1) {
                return self::result('confident', $high[0], $high);
            }

            if (($keeper = self::collapseDuplicates($high, $db)) !== null) {
                return self::result('confident', $keeper, $high);
            }

            if ($person['ext'] !== '') {
                $sameExt = array_values(array_filter($high, fn (int $id) => $db['rows'][$id]['ext'] === $person['ext']));

                if (count($sameExt) === 1) {
                    return self::result('confident', $sameExt[0], $high);
                }
            }

            return self::result('ambiguous', null, $high);
        }

        if ($medium !== []) {
            if (count($medium) === 1) {
                return self::result('loose', $medium[0], $medium);
            }

            $keeper = self::collapseDuplicates($medium, $db);

            return $keeper !== null ? self::result('loose', $keeper, $medium) : self::result('ambiguous', null, $medium);
        }

        return self::result('not_found', null, []);
    }

    /**
     * Sorts every person into what will be filed or approved, what needs a human look,
     * and what is skipped. A confident match that is already filed but not yet approved
     * still goes to `to_file` (it will be approved); one already approved is only counted.
     * A confident match whose date breaks the year rule is reported, never filed.
     *
     * @param  list<array<string, mixed>>  $people
     * @param  list<array{row: int, message: string, name: string}>  $parseErrors
     * @return array{to_file: list<array{graduate_id: int, date: string}>, review: list<array<string, mixed>>, counts: array<string, int>, date_errors: list<array{row: int, name: string, message: string}>}
     */
    public function preview(array $people, array $parseErrors = []): array
    {
        $db = $this->loadIndex();
        $matches = [];
        $claims = [];

        foreach ($people as $i => $person) {
            $matches[$i] = self::matchPerson($person, $db);

            if ($matches[$i]['status'] === 'confident') {
                $claims[$matches[$i]['graduate_id']][] = $i;
            }
        }

        // One saved record claimed by two different people in the file is not safe to file automatically.
        foreach ($claims as $graduateId => $indexes) {
            if (count($indexes) > 1) {
                foreach ($indexes as $i) {
                    $matches[$i] = ['status' => 'claimed', 'graduate_id' => $graduateId, 'candidates' => [$graduateId]];
                }
            }
        }

        $toFile = [];
        $review = [];
        $dateErrors = [];
        $counts = ['people' => count($people), 'to_file' => 0, 'already_approved' => 0, 'review' => 0, 'not_found' => 0, 'invalid' => count($parseErrors), 'invalid_date' => 0];

        foreach ($people as $i => $person) {
            $match = $matches[$i];

            if ($match['status'] === 'confident') {
                $saved = $db['rows'][$match['graduate_id']];

                if ($saved['approved']) {
                    $counts['already_approved']++;
                } elseif ($error = ApplicationService::dateError($saved['grad_year'], $person['date'], 'date in the file')) {
                    // The file's date is both the filing and the approval date.
                    $dateErrors[] = ['row' => $person['row'], 'name' => trim("{$person['last']}, {$person['first']}", ' ,'), 'message' => $error];
                    $counts['invalid_date']++;
                    $counts['invalid']++;
                } else {
                    $toFile[] = ['graduate_id' => $match['graduate_id'], 'date' => $person['date']];
                    $counts['to_file']++;
                }
            } elseif ($match['status'] === 'not_found') {
                $counts['not_found']++;
            } else {
                $counts['review']++;
                $review[] = [
                    'status' => $match['status'],
                    'reason' => self::REASONS[$match['status']],
                    'person' => $person,
                    'candidate_ids' => array_map('intval', $match['candidates']),
                    'saved' => array_map(fn (int $id) => ['name' => $db['rows'][$id]['name'], 'school' => $db['rows'][$id]['school'], 'year' => $db['rows'][$id]['year']], $match['candidates']),
                ];
            }
        }

        return ['to_file' => $toFile, 'review' => $review, 'counts' => $counts, 'date_errors' => $dateErrors];
    }

    /**
     * @param  list<int>  $candidates
     * @return array{status: string, graduate_id: int|null, candidates: list<int>}
     */
    private static function result(string $status, ?int $id, array $candidates): array
    {
        return ['status' => $status, 'graduate_id' => $id, 'candidates' => $candidates];
    }
}

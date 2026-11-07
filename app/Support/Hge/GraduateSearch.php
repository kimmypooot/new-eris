<?php

namespace App\Support\Hge;

use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * The Look-Up query: saved graduates with their school, source list and
 * application, filtered by school, year, name and application status, plus
 * the Excel-style per-column value filters and a header sort.
 *
 * Every filterable column has one SQL expression that yields the value shown
 * in that column (NULL is shown as BLANKS), so the same expression drives the
 * filter, the sort and the list of values offered in the filter box.
 */
class GraduateSearch
{
    public const COLUMNS = ['name', 'course', 'school', 'honor', 'graduated', 'status', 'applied', 'approved'];

    public const PER_PAGE = 25;

    /**
     * @param  array{school_id?: int|null, year?: int|null, name?: string, status?: string, applied_year?: int|null, columns?: array<string, list<?string>>, sort?: string, dir?: string}  $filters
     */
    public function __construct(private readonly array $filters = []) {}

    /**
     * The column filters from their JSON form (`?cf={"school":["X",null]}`):
     * known columns only, each a list of strings (null is BLANKS), capped so a
     * hand-built URL cannot bind thousands of values. Anything malformed gives none.
     *
     * @return array<string, list<?string>>
     */
    public static function parseColumnFilters(?string $json): array
    {
        return ColumnFilters::parse($json, self::COLUMNS);
    }

    /**
     * The SQL expression behind each column.
     *
     * @return array<string, string>
     */
    public static function expressions(): array
    {
        $school = DB::getDriverName() === 'sqlite'
            ? "s.school_name || '-' || TRIM(s.campus)"
            : "CONCAT(s.school_name, '-', TRIM(s.campus))";

        return [
            'name' => "NULLIF(TRIM(g.graduate_name), '')",
            'course' => "NULLIF(TRIM(g.course), '')",
            'school' => "CASE WHEN s.campus IS NULL OR TRIM(s.campus) = '' THEN s.school_name ELSE {$school} END",
            'honor' => 'g.latin_honor',
            'graduated' => 'CAST(g.graduation_date AS CHAR)',
            'status' => "CASE WHEN a.approved_at IS NOT NULL THEN 'APPROVED' WHEN a.id IS NOT NULL THEN 'PROCESSING' ELSE NULL END",
            'applied' => 'CAST(a.application_date AS CHAR)',
            'approved' => 'CAST(a.approved_at AS CHAR)',
        ];
    }

    /**
     * One page of results, each row with its duplicate flag and the
     * confirmed-duplicate findings against it.
     */
    public function paginate(int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $expressions = self::expressions();
        $sort = $this->filters['sort'] ?? '';
        $query = $this->base()
            ->select([
                'g.id', 'g.graduate_name', 'g.course', 'g.latin_honor', 'g.graduation_date', 'g.graduation_year', 'g.source',
                's.school_name', 's.campus', 'u.id as upload_id', 'u.original_filename', 'u.created_at as uploaded_at',
                'a.id as application_id', 'a.application_date', 'a.approved_at',
            ]);

        if (isset($expressions[$sort])) {
            $direction = ($this->filters['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
            $query->orderByRaw("{$expressions[$sort]} {$direction}");

            if ($sort !== 'name') {
                $query->orderBy('g.graduate_name');
            }
        } else {
            $query->orderBy('g.graduate_name');
        }

        $page = $query->orderBy('g.id')->paginate($perPage);

        $ids = $page->getCollection()->pluck('id')->all();
        $duplicates = DuplicateNames::flag($ids);
        $findings = $this->findings($ids);

        return $page->through(fn (object $row) => [
            'id' => $row->id,
            'graduate_name' => $row->graduate_name,
            'course' => $row->course,
            'latin_honor' => $row->latin_honor,
            'graduation_date' => $row->graduation_date,
            'graduation_year' => (int) $row->graduation_year,
            'source' => $row->source,
            'school' => trim((string) $row->campus) === '' ? $row->school_name : $row->school_name.'-'.trim($row->campus),
            'upload_id' => $row->upload_id,
            'original_filename' => $row->original_filename,
            'uploaded_at' => $row->uploaded_at,
            'application_date' => $row->application_date,
            'approved_at' => $row->approved_at,
            'status' => $row->approved_at !== null ? 'approved' : ($row->application_id !== null ? 'processing' : null),
            'is_duplicate' => in_array($row->id, $duplicates, true),
            'duplicate_findings' => $findings[$row->id]['count'] ?? 0,
            'duplicate_tooltip' => $findings[$row->id]['tooltip'] ?? '',
        ]);
    }

    /**
     * The distinct values of one column (with how many records carry each)
     * among the records the OTHER filters allow, for the filter box. At most
     * `$limit` values come back; `blank_count` is how many records have none.
     *
     * @return array{values: list<array{value: string, count: int}>, blank_count: int, truncated: bool}
     */
    public function columnValues(string $column, string $search = '', int $limit = 200): array
    {
        $expression = self::expressions()[$column] ?? throw new \InvalidArgumentException("Unknown column {$column}.");

        return ColumnFilters::values(fn () => $this->base($column), $expression, $search, $limit);
    }

    /**
     * The filtered query. `$exceptColumn` leaves that column's own filter out,
     * which is how an Excel filter list works: it offers every value the other
     * filters still allow, not only the ones already ticked.
     */
    private function base(?string $exceptColumn = null): Builder
    {
        $query = DB::table('hge_graduates as g')
            ->join('hge_schools as s', 's.id', '=', 'g.school_id')
            ->join('hge_uploads as u', 'u.id', '=', 'g.upload_id')
            ->leftJoin('hge_applications as a', 'a.graduate_id', '=', 'g.id');

        $f = $this->filters;

        if (! empty($f['school_id'])) {
            $query->where('g.school_id', (int) $f['school_id']);
        }

        if (! empty($f['year'])) {
            $query->where('g.graduation_year', (int) $f['year']);
        }

        if (($name = trim((string) ($f['name'] ?? ''))) !== '') {
            $query->where('g.graduate_name', 'like', '%'.addcslashes($name, '\\%_').'%');
        }

        // Filed but not yet approved, or filed and approved.
        if (($f['status'] ?? '') === 'pending') {
            $query->whereNotNull('a.id')->whereNull('a.approved_at');
        } elseif (($f['status'] ?? '') === 'approved') {
            $query->whereNotNull('a.id')->whereNotNull('a.approved_at');
        }

        // Applications FILED in this calendar year, whatever year the applicant graduated.
        if (! empty($f['applied_year'])) {
            $query->whereBetween('a.application_date', ["{$f['applied_year']}-01-01", "{$f['applied_year']}-12-31"]);
        }

        ColumnFilters::apply($query, $f['columns'] ?? [], self::expressions(), $exceptColumn);

        return $query;
    }

    /**
     * For a page of results: per saved record that has confirmed duplicates
     * removed against it, how many, and the hover text (the latest one).
     *
     * @param  list<int>  $graduateIds
     * @return array<int, array{count: int, tooltip: string}>
     */
    private function findings(array $graduateIds): array
    {
        if ($graduateIds === []) {
            return [];
        }

        $summary = [];

        foreach (DB::table('hge_duplicate_findings')->whereIn('original_graduate_id', $graduateIds)->orderByDesc('found_at')->orderByDesc('id')->get() as $row) {
            $summary[$row->original_graduate_id] ??= ['count' => 0, 'latest' => $row];
            $summary[$row->original_graduate_id]['count']++;
        }

        return array_map(function (array $entry): array {
            $latest = $entry['latest'];
            $parts = array_filter([
                $latest->school,
                $latest->course !== '' ? $latest->course : null,
                $latest->graduation_year !== null ? "year graduated {$latest->graduation_year}" : null,
                $latest->graduation_date !== null ? 'date graduated '.date('d F Y', strtotime($latest->graduation_date)) : null,
            ]);
            $times = $entry['count'] === 1 ? 'time' : 'times';

            return [
                'count' => $entry['count'],
                'tooltip' => mb_strtoupper("Duplicate found {$entry['count']} {$times}. Latest: ".implode(' — ', $parts)." (from {$latest->source_filename}). Click for details."),
            ];
        }, $summary);
    }
}

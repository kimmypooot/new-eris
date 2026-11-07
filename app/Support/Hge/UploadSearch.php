<?php

namespace App\Support\Hge;

use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * The School Records list: uploaded lists with their school, record count and
 * review status, filtered by school and school year plus the Excel-style
 * column filters and a header sort. Unfinished uploads come first by default,
 * the neglected ones at the very top, so they are not forgotten.
 */
class UploadSearch
{
    public const COLUMNS = ['school', 'year', 'records', 'uploaded', 'status', 'file'];

    public const PER_PAGE = 20;

    /**
     * @param  array{school_id?: int|null, school_year?: string|null, columns?: array<string, list<?string>>, sort?: string, dir?: string}  $filters
     */
    public function __construct(private readonly array $filters = []) {}

    /**
     * @return array<string, string>
     */
    public static function expressions(): array
    {
        $school = DB::getDriverName() === 'sqlite'
            ? "s.school_name || '-' || TRIM(s.campus)"
            : "CONCAT(s.school_name, '-', TRIM(s.campus))";

        return [
            'school' => "CASE WHEN s.campus IS NULL OR TRIM(s.campus) = '' THEN s.school_name ELSE {$school} END",
            'year' => 'u.school_year',
            'records' => 'CAST(u.records_extracted AS CHAR)',
            'uploaded' => 'SUBSTR(CAST(u.created_at AS CHAR), 1, 10)',
            'status' => 'u.extraction_status',
            'file' => 'u.original_filename',
        ];
    }

    public function paginate(int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $expressions = self::expressions();
        $sort = $this->filters['sort'] ?? '';
        $query = $this->base()->select(['u.id', 'u.school_year', 'u.original_filename', 'u.stored_filename', 'u.created_at as uploaded_at', 'u.updated_at', 'u.records_extracted', 'u.extraction_status', 's.school_name', 's.campus']);

        if (isset($expressions[$sort])) {
            $query->orderByRaw($expressions[$sort].(($this->filters['dir'] ?? 'asc') === 'desc' ? ' DESC' : ' ASC'));
        } else {
            // Unfinished first, the longest-waiting at the very top; the finished ones newest first.
            $query->orderByRaw("(u.extraction_status <> 'reviewed') DESC")
                ->orderByRaw("CASE WHEN u.extraction_status <> 'reviewed' THEN u.created_at END ASC")
                ->orderByDesc('u.created_at');
        }

        return $query->orderBy('u.id')->paginate($perPage)->through(fn (object $row) => [
            'id' => $row->id,
            'school' => trim((string) $row->campus) === '' ? $row->school_name : $row->school_name.'-'.trim($row->campus),
            'school_year' => $row->school_year,
            'original_filename' => $row->original_filename,
            'is_template' => str_ends_with($row->stored_filename, '.xlsx'),
            'uploaded_at' => substr((string) $row->uploaded_at, 0, 10),
            'updated_at' => $row->updated_at,
            'records' => (int) $row->records_extracted,
            'status' => $row->extraction_status,
        ]);
    }

    /**
     * @return array{values: list<array{value: string, count: int}>, blank_count: int, truncated: bool}
     */
    public function columnValues(string $column, string $search = '', int $limit = 200): array
    {
        $expression = self::expressions()[$column] ?? throw new \InvalidArgumentException("Unknown column {$column}.");

        return ColumnFilters::values(fn () => $this->base($column), $expression, $search, $limit);
    }

    /**
     * How many uploads are finished (reviewed and saved) and how many still need someone.
     *
     * @return array{completed: int, pending: int}
     */
    public static function summary(): array
    {
        $completed = DB::table('hge_uploads')->where('extraction_status', 'reviewed')->count();

        return ['completed' => $completed, 'pending' => DB::table('hge_uploads')->count() - $completed];
    }

    private function base(?string $exceptColumn = null): Builder
    {
        $query = DB::table('hge_uploads as u')->join('hge_schools as s', 's.id', '=', 'u.school_id');
        $f = $this->filters;

        if (! empty($f['school_id'])) {
            $query->where('u.school_id', (int) $f['school_id']);
        }

        if (! empty($f['school_year'])) {
            $query->where('u.school_year', (string) $f['school_year']);
        }

        ColumnFilters::apply($query, $f['columns'] ?? [], self::expressions(), $exceptColumn);

        return $query;
    }
}

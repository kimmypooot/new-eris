<?php

namespace App\Support\Hge;

use Illuminate\Database\Query\Builder;

/**
 * The Excel-style column filters of the HGE tables: ticked values per column
 * (null is "blanks"), carried in the URL as JSON (`?cf={"school":["X",null]}`).
 */
class ColumnFilters
{
    private const MAX_VALUES_PER_COLUMN = 500;

    /**
     * Known columns only, each a list of strings (null is blanks), capped so a
     * hand-built URL cannot bind thousands of values. Anything malformed gives none.
     *
     * @param  list<string>  $known
     * @return array<string, list<?string>>
     */
    public static function parse(?string $json, array $known): array
    {
        $decoded = $json === null || trim($json) === '' ? null : json_decode($json, true);

        if (! is_array($decoded)) {
            return [];
        }

        $result = [];

        foreach ($decoded as $column => $values) {
            if (! in_array($column, $known, true) || ! is_array($values)) {
                continue;
            }

            $clean = [];

            foreach ($values as $value) {
                if ($value === null) {
                    $clean['blank'] = null;
                } elseif (is_string($value) && mb_strlen($value) <= 255) {
                    $clean['v:'.$value] = $value;
                }

                if (count($clean) >= self::MAX_VALUES_PER_COLUMN) {
                    break;
                }
            }

            if ($clean !== []) {
                $result[$column] = array_values($clean);
            }
        }

        return $result;
    }

    /**
     * Adds the ticked values as conditions. `$except` leaves one column's own
     * filter out, which is how a filter list offers every value the OTHER
     * filters still allow, not only the ones already ticked.
     *
     * @param  array<string, list<?string>>  $columns
     * @param  array<string, string>  $expressions  the SQL that yields the value each column shows
     */
    public static function apply(Builder $query, array $columns, array $expressions, ?string $except = null): void
    {
        foreach ($columns as $column => $values) {
            if ($column === $except || ! isset($expressions[$column]) || $values === []) {
                continue;
            }

            $literals = array_values(array_filter($values, fn ($value) => $value !== null));
            $parts = [];

            if (count($literals) !== count($values)) {
                $parts[] = "{$expressions[$column]} IS NULL";
            }

            if ($literals !== []) {
                $parts[] = "{$expressions[$column]} IN (".implode(', ', array_fill(0, count($literals), '?')).')';
            }

            $query->whereRaw('('.implode(' OR ', $parts).')', $literals);
        }
    }

    /**
     * The distinct values of one column with how many rows carry each, for a
     * filter box. At most `$limit` come back; blanks are counted only without a search.
     *
     * @param  callable(): Builder  $base  a fresh filtered query (the column's own filter left out)
     * @return array{values: list<array{value: string, count: int}>, blank_count: int, truncated: bool}
     */
    public static function values(callable $base, string $expression, string $search = '', int $limit = 200): array
    {
        $search = trim($search);
        $query = $base()->whereRaw("{$expression} IS NOT NULL");

        if ($search !== '') {
            $query->whereRaw("{$expression} LIKE ?", ['%'.addcslashes($search, '\\%_').'%']);
        }

        $rows = $query->selectRaw("{$expression} as v, COUNT(*) as c")->groupBy('v')->orderBy('v')->limit($limit + 1)->get();

        return [
            'values' => $rows->take($limit)->map(fn (object $row) => ['value' => (string) $row->v, 'count' => (int) $row->c])->all(),
            'blank_count' => $search === '' ? $base()->whereRaw("{$expression} IS NULL")->count() : 0,
            'truncated' => $rows->count() > $limit,
        ];
    }
}

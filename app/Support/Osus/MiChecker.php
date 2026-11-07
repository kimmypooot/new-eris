<?php

namespace App\Support\Osus;

/**
 * The MI Checker's rule: the middle initial (MI) of a person must agree with
 * their middle name (MName).
 */
class MiChecker
{
    public const MODULE = 'mi_checker';

    public const MAX_ROWS = 50000;

    /**
     * The places of the MName and MI columns (matched ignoring case), or null
     * for a column the header lacks.
     *
     * @param  list<string>  $headers
     * @return array{mname: int|null, mi: int|null}
     */
    public static function columns(array $headers): array
    {
        $found = ['mname' => null, 'mi' => null];

        foreach ($headers as $index => $header) {
            $name = strtolower(trim($header));

            if (array_key_exists($name, $found)) {
                $found[$name] = $index;
            }
        }

        return $found;
    }

    /**
     * What MI may hold for a middle name: the first word's initial, the last
     * word's initial, and all the initials together ("SANTOS REYES" accepts S,
     * R and SR). A single word accepts its initial only. "DELA CRUZ" and
     * "DE LA CRUZ" are the same name and accept D, C, DC and DLC.
     *
     * @return list<string>
     */
    public static function accepted(string $mname): array
    {
        $words = array_values(array_filter(preg_split('/\s+/', trim($mname)), fn (string $word) => $word !== ''));

        if ($words === []) {
            return [];
        }

        if (in_array(mb_strtoupper(implode(' ', $words)), ['DELA CRUZ', 'DE LA CRUZ'], true)) {
            return ['D', 'C', 'DC', 'DLC'];
        }

        $initials = array_map(fn (string $word) => mb_strtoupper(mb_substr($word, 0, 1)), $words);

        if (count($words) === 1) {
            return [$initials[0]];
        }

        return array_values(array_unique([$initials[0], $initials[count($initials) - 1], implode('', $initials)]));
    }

    /**
     * The rows whose MI does not agree with their MName: MI must be blank when
     * MName is, and one of the accepted values (ignoring case) when it is not.
     * Row numbers count the header as row 1, as in the spreadsheet.
     *
     * @param  list<list<string>>  $data
     * @return list<array{index: int, number: int, cells: list<string>, issue: string, accepted: list<string>}>
     */
    public static function violations(array $data, int $mnameColumn, int $miColumn): array
    {
        $violations = [];

        foreach ($data as $index => $row) {
            $mname = trim($row[$mnameColumn] ?? '');
            $mi = trim($row[$miColumn] ?? '');
            $accepted = self::accepted($mname);
            $issue = null;

            if ($mname === '') {
                if ($mi !== '') {
                    $issue = "MName is blank but MI is not blank (MI = \"{$mi}\").";
                }
            } elseif ($mi === '') {
                $issue = 'MName is not blank but MI is empty.';
            } elseif (! in_array(mb_strtoupper($mi), $accepted, true)) {
                $issue = "MI \"{$mi}\" is not valid for MName \"{$mname}\".";
            }

            if ($issue !== null) {
                $violations[] = ['index' => $index, 'number' => $index + 2, 'cells' => $row, 'issue' => $issue, 'accepted' => $accepted];
            }
        }

        return $violations;
    }
}

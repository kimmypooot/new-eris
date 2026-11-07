<?php

namespace App\Support\Spels;

use App\Enums\Eligibility;
use App\Models\SpelsEligible;
use App\Support\Csv\CsvFile;
use App\Support\Csv\ImportResult;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Loads a CSV of eligibles into one eligibility. As in the legacy import the
 * columns are positional: certificate no., date granted, date of effectivity,
 * last, first, middle and extension name, date of birth, place of birth. A
 * header row is skipped if there is one. A repeated certificate number
 * updates that person. Dates may be written 2024-03-15, 03/15/2024 or
 * "Mar 15 2024"; a date that cannot be read rejects the row.
 */
class EligibleImporter
{
    private const CHUNK = 500;

    public function import(Eligibility $eligibility, UploadedFile $file): ImportResult
    {
        $result = new ImportResult;
        $batch = [];
        $first = true;

        DB::transaction(function () use ($eligibility, $file, $result, &$batch, &$first) {
            CsvFile::eachRow($file, function (array $cells, int $line) use ($eligibility, $result, &$batch, &$first) {
                $isFirst = $first;
                $first = false;

                if ($isFirst && preg_match('/cert/i', $cells[0])) {
                    return;
                }

                [$certno, $issued, $effective, $lname, $fname, $mname, $extname, $born, $place] = array_pad(array_slice($cells, 0, 9), 9, '');

                $problems = [];
                foreach (['certificate number' => $certno, 'last name' => $lname, 'first name' => $fname] as $label => $value) {
                    if ($value === '') {
                        $problems[] = "{$label} is empty";
                    }
                }

                $dates = [];
                foreach (['date granted' => $issued, 'date of effectivity' => $effective, 'date of birth' => $born] as $label => $value) {
                    $date = $this->date($value);

                    if ($date === false) {
                        $problems[] = "{$label} is not a date";
                    }

                    $dates[] = $date ?: null;
                }

                if ($problems !== []) {
                    $result->reject($line, implode('; ', $problems));

                    return;
                }

                $batch[$certno] = [
                    'eligibility' => $eligibility->value,
                    'certno' => strip_tags($certno),
                    'issue_date' => $dates[0],
                    'eff_date' => $dates[1],
                    'lname' => strip_tags($lname),
                    'fname' => strip_tags($fname),
                    'mname' => strip_tags($mname) ?: null,
                    'extname' => strip_tags($extname) ?: null,
                    'birth_date' => $dates[2],
                    'birth_place' => strip_tags($place) ?: null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $result->imported++;

                if (count($batch) >= self::CHUNK) {
                    $this->save($batch);
                    $batch = [];
                }
            });

            if ($result->imported === 0) {
                throw ValidationException::withMessages(['csv_file' => 'The CSV file contains no valid rows.']);
            }

            $this->save($batch);
        });

        return $result;
    }

    /**
     * A date as Y-m-d, null when blank, false when it cannot be read.
     */
    private function date(string $value): string|false|null
    {
        if ($value === '') {
            return null;
        }

        foreach (['!Y-m-d', '!m/d/Y', '!n/j/Y', '!M j Y', '!M j, Y', '!F j, Y', '!d-M-Y', '!j-M-y'] as $format) {
            $date = Carbon::hasFormat($value, ltrim($format, '!')) ? $this->parse($value, $format) : null;

            if ($date !== null) {
                return $date;
            }
        }

        return false;
    }

    private function parse(string $value, string $format): ?string
    {
        try {
            $date = Carbon::createFromFormat($format, $value);
        } catch (Throwable) {
            return null;
        }

        return $date !== false && $date->year >= 1900 && $date->year <= 2200 ? $date->toDateString() : null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $batch
     */
    private function save(array $batch): void
    {
        if ($batch !== []) {
            SpelsEligible::upsert(array_values($batch), ['eligibility', 'certno'], ['issue_date', 'eff_date', 'lname', 'fname', 'mname', 'extname', 'birth_date', 'birth_place', 'updated_at']);
        }
    }
}

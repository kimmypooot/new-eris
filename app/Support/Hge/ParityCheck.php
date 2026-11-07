<?php

namespace App\Support\Hge;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Compares the legacy HGE database with the imported hge_* tables, to prove the
 * move lost nothing. Three kinds of check, all read-only:
 *
 *  - row counts of every imported table pair;
 *  - a fingerprint of the content of the four core tables (a hash over their
 *    key columns, row by row in id order), so a changed value shows up even when
 *    the counts agree;
 *  - the dashboard's figures per graduation year, computed here from the legacy
 *    rows by the old rules and compared with what FilingReport shows.
 *
 * It is meant for the moment of cutover, with the legacy app no longer taking
 * writes. Rows added or changed in ERIS since the import will, rightly, differ.
 */
class ParityCheck
{
    /** Legacy table => imported table. App settings are left out: secrets are not copied. */
    public const TABLES = [
        'schools' => 'hge_schools',
        'latin_honor_uploads' => 'hge_uploads',
        'latin_honor_graduates' => 'hge_graduates',
        'graduate_applications' => 'hge_applications',
        'extraction_review_drafts' => 'hge_drafts',
        'graduate_recycle_bin' => 'hge_recycled_graduates',
        'recycle_bin_items' => 'hge_recycle_items',
        'bulk_hge_review_items' => 'hge_bulk_review_items',
        'graduate_duplicate_findings' => 'hge_duplicate_findings',
        'ocr_course_keywords' => 'hge_ocr_keywords',
    ];

    /** Table => the columns whose values are fingerprinted (the same names on both sides). */
    private const FINGERPRINTS = [
        'schools' => ['hge_schools', ['id', 'school_name', 'campus', 'status']],
        'latin_honor_uploads' => ['hge_uploads', ['id', 'school_id', 'school_year', 'original_filename', 'file_hash', 'upload_number', 'extraction_status', 'records_extracted']],
        'latin_honor_graduates' => ['hge_graduates', ['id', 'upload_id', 'school_id', 'graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year']],
        'graduate_applications' => ['hge_applications', ['id', 'graduate_id', 'application_date', 'approved_at']],
    ];

    public function __construct(private readonly Connection $legacy) {}

    /**
     * @return list<array{check: string, legacy: string, imported: string, ok: bool}>
     */
    public function run(): array
    {
        return [...$this->counts(), ...$this->fingerprints(), ...$this->yearFigures()];
    }

    /**
     * @param  list<array{ok: bool}>  $checks
     */
    public static function passed(array $checks): bool
    {
        return collect($checks)->every(fn (array $check) => $check['ok']);
    }

    /**
     * @return list<array{check: string, legacy: string, imported: string, ok: bool}>
     */
    private function counts(): array
    {
        $checks = [];

        foreach (self::TABLES as $from => $to) {
            $checks[] = $this->check("rows: {$from} → {$to}", $this->legacy->table($from)->count(), DB::table($to)->count());
        }

        return $checks;
    }

    /**
     * @return list<array{check: string, legacy: string, imported: string, ok: bool}>
     */
    private function fingerprints(): array
    {
        $checks = [];

        foreach (self::FINGERPRINTS as $from => [$to, $columns]) {
            $checks[] = $this->check("content: {$from}", $this->fingerprint($this->legacy, $from, $columns), $this->fingerprint(DB::connection(), $to, $columns));
        }

        return $checks;
    }

    /**
     * @param  list<string>  $columns
     */
    private function fingerprint(Connection $connection, string $table, array $columns): string
    {
        $hash = hash_init('sha1');

        foreach ($connection->table($table)->select($columns)->orderBy('id')->lazy(2000) as $row) {
            hash_update($hash, implode("\x1f", array_map(fn ($column) => (string) ($row->{$column} ?? ''), $columns))."\n");
        }

        return substr(hash_final($hash), 0, 12);
    }

    /**
     * The report's per-year figures from the legacy rows by the old rules, against FilingReport, for every year a class graduated or an application was filed.
     *
     * @return list<array{check: string, legacy: string, imported: string, ok: bool}>
     */
    private function yearFigures(): array
    {
        $reports = app(FilingReport::class);
        $graduationYears = $this->legacy->table('latin_honor_graduates')->distinct()->pluck('graduation_year')->map(fn ($year) => (int) $year);
        $filedYears = $this->legacy->table('graduate_applications')->distinct()->pluck('application_date')->map(fn ($date) => (int) substr((string) $date, 0, 4));
        $years = $graduationYears->merge($filedYears)->unique()->sortDesc()->values();
        $checks = [];

        foreach ($years as $year) {
            $graduates = $this->legacy->table('latin_honor_graduates as g')->where('g.graduation_year', $year);
            $onRecord = (clone $graduates)->count();
            $applied = (clone $graduates)->join('graduate_applications as a', 'a.graduate_id', '=', 'g.id')->count();
            $approved = (clone $graduates)->join('graduate_applications as a', 'a.graduate_id', '=', 'g.id')->whereNotNull('a.approved_at')->count();

            $received = $this->legacy->table('graduate_applications as a')->join('latin_honor_graduates as g', 'g.id', '=', 'a.graduate_id')
                ->whereBetween('a.application_date', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)]);
            $receivedAll = (clone $received)->count();
            $receivedOther = (clone $received)->where('g.graduation_year', '<>', $year)->count();

            $report = $reports->report($year);
            $in = $reports->receivedIn($year);

            $checks[] = $this->check("{$year} graduates: on record / applied / approved", "{$onRecord} / {$applied} / {$approved}", "{$report['total_on_record']} / {$report['total_applied']} / {$report['total_approved']}");
            $checks[] = $this->check("{$year} applications received / from other years", "{$receivedAll} / {$receivedOther}", "{$in['applied']} / {$in['other_applied']}");
        }

        return $checks;
    }

    /**
     * @return array{check: string, legacy: string, imported: string, ok: bool}
     */
    private function check(string $name, int|string $legacy, int|string $imported): array
    {
        return ['check' => $name, 'legacy' => (string) $legacy, 'imported' => (string) $imported, 'ok' => (string) $legacy === (string) $imported];
    }
}

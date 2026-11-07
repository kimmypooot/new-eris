<?php

namespace App\Support\Hge;

use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind the HGE dashboard and the filing report download.
 *
 * Two populations are kept apart on purpose. The per-school report is scoped by
 * the year the graduates finished (ON RECORD, filing rate): a graduating class.
 * "Received" is scoped by the year the application was filed, whatever year the
 * applicant graduated. Dates are compared as ranges so the same queries run on
 * MySQL and SQLite.
 *
 * @phpstan-type SchoolRow array{school_id: int, school_name: string, campus: string, school_display: string, on_record: int, applied: int, approved: int, filing_rate: float, approval_rate: float}
 */
class FilingReport
{
    /** The download's "range of years" options and how many graduation years each reaches back. */
    public const RANGES = ['past5' => 5, 'past4' => 4, 'past3' => 3, 'past2' => 2];

    /**
     * Every graduation year on record, newest first.
     *
     * @return list<int>
     */
    public function graduationYears(): array
    {
        return HgeGraduate::query()->distinct()->orderByDesc('graduation_year')->pluck('graduation_year')
            ->map(fn ($year) => (int) $year)->all();
    }

    /**
     * Every year an application was filed in, newest first.
     *
     * @return list<int>
     */
    public function applicationYears(): array
    {
        return HgeApplication::query()->distinct()->pluck('application_date')
            ->map(fn ($date) => (int) substr((string) $date, 0, 4))->unique()->sort()->reverse()->values()->all();
    }

    /**
     * The years the dashboard's slicer offers: graduation years and filing years
     * together (they can differ), newest first.
     *
     * @return list<int>
     */
    public function dashboardYears(): array
    {
        $years = array_values(array_unique([...$this->graduationYears(), ...$this->applicationYears()]));
        rsort($years);

        return $years;
    }

    /**
     * The headline counts, which do not depend on the selected year.
     *
     * @return array{total_graduates: int, schools_with_records: int, active_schools: int, uploads: int}
     */
    public function totals(): array
    {
        return [
            'total_graduates' => HgeGraduate::query()->count(),
            'schools_with_records' => HgeUpload::query()->distinct()->count('school_id'),
            'active_schools' => HgeSchool::query()->where('status', 'active')->count(),
            'uploads' => HgeUpload::query()->count(),
        ];
    }

    /**
     * Latin Honor graduates on record per school for the graduation years
     * $from..$to, against how many filed and how many were approved. A school
     * without a graduate in the range is left out.
     *
     * @return array{total_on_record: int, total_applied: int, total_approved: int, filing_rate: float, approval_rate: float, schools: list<SchoolRow>}
     */
    public function report(int $from, ?int $to = null): array
    {
        $to ??= $from;

        $rows = DB::table('hge_schools as s')
            ->join('hge_graduates as g', fn ($join) => $join->on('g.school_id', '=', 's.id')->whereBetween('g.graduation_year', [$from, $to]))
            ->leftJoin('hge_applications as a', 'a.graduate_id', '=', 'g.id')
            ->groupBy('s.id', 's.school_name', 's.campus')
            ->orderBy('s.school_name')->orderBy('s.campus')
            ->selectRaw('s.id as school_id, s.school_name, s.campus, count(g.id) as on_record, count(a.id) as applied, count(a.approved_at) as approved')
            ->get();

        $schools = [];
        $totals = ['on_record' => 0, 'applied' => 0, 'approved' => 0];

        foreach ($rows as $row) {
            $onRecord = (int) $row->on_record;
            $applied = (int) $row->applied;
            $approved = (int) $row->approved;
            $totals['on_record'] += $onRecord;
            $totals['applied'] += $applied;
            $totals['approved'] += $approved;

            $schools[] = [
                'school_id' => (int) $row->school_id,
                'school_name' => $row->school_name,
                'campus' => (string) $row->campus,
                'school_display' => self::schoolDisplay($row->school_name, $row->campus),
                'on_record' => $onRecord,
                'applied' => $applied,
                'approved' => $approved,
                'filing_rate' => self::rate($applied, $onRecord),
                'approval_rate' => self::rate($approved, $applied),
            ];
        }

        return [
            'total_on_record' => $totals['on_record'],
            'total_applied' => $totals['applied'],
            'total_approved' => $totals['approved'],
            'filing_rate' => self::rate($totals['applied'], $totals['on_record']),
            'approval_rate' => self::rate($totals['approved'], $totals['applied']),
            'schools' => $schools,
        ];
    }

    /**
     * The report's schools, best filing rate first (then by name).
     *
     * @param  list<SchoolRow>  $schools
     * @return list<SchoolRow>
     */
    public static function byFilingRate(array $schools): array
    {
        usort($schools, fn (array $a, array $b) => $b['filing_rate'] <=> $a['filing_rate'] ?: strcasecmp($a['school_display'], $b['school_display']));

        return $schools;
    }

    /**
     * Applications received in a calendar year, whatever year the applicant
     * graduated, and the part that belongs to graduates of other years.
     *
     * @return array{applied: int, approved: int, processing: int, other_applied: int, other_approved: int, other_processing: int}
     */
    public function receivedIn(int $year): array
    {
        $row = DB::table('hge_applications as a')
            ->join('hge_graduates as g', 'g.id', '=', 'a.graduate_id')
            ->whereBetween('a.application_date', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])
            ->selectRaw('count(*) as applied, count(a.approved_at) as approved')
            ->selectRaw('coalesce(sum(case when g.graduation_year <> ? then 1 else 0 end), 0) as other_applied', [$year])
            ->selectRaw('coalesce(sum(case when g.graduation_year <> ? and a.approved_at is not null then 1 else 0 end), 0) as other_approved', [$year])
            ->first();

        $applied = (int) $row->applied;
        $approved = (int) $row->approved;
        $otherApplied = (int) $row->other_applied;
        $otherApproved = (int) $row->other_approved;

        return [
            'applied' => $applied,
            'approved' => $approved,
            'processing' => $applied - $approved,
            'other_applied' => $otherApplied,
            'other_approved' => $otherApproved,
            'other_processing' => $otherApplied - $otherApproved,
        ];
    }

    /**
     * Graduates per Latin Honor for the graduation years $from..$to.
     *
     * @return array{'CUM LAUDE': int, 'MAGNA CUM LAUDE': int, 'SUMMA CUM LAUDE': int}
     */
    public function honorTiers(int $from, ?int $to = null): array
    {
        $counts = ['CUM LAUDE' => 0, 'MAGNA CUM LAUDE' => 0, 'SUMMA CUM LAUDE' => 0];

        $rows = HgeGraduate::query()->whereBetween('graduation_year', [$from, $to ?? $from])
            ->selectRaw('latin_honor, count(*) as total')->groupBy('latin_honor')->pluck('total', 'latin_honor');

        foreach ($rows as $honor => $total) {
            $counts[$honor] = (int) $total;
        }

        return $counts;
    }

    /**
     * One point per month from January of $from to December of $to, oldest
     * first, empty months included. Each series sits on its own date: graduates
     * on their graduation month (those without a date are counted apart),
     * processing applications on the month they were filed, approvals on the
     * month they were approved. The series answer "what happened that month",
     * not "which year does this belong to", so they do not sum to a year.
     *
     * @return array{months: list<array{year: int, month: int, on_record: int, processing: int, approved: int}>, undated: int}
     */
    public function monthly(int $from, int $to): array
    {
        $start = sprintf('%04d-01-01', $from);
        $end = sprintf('%04d-12-31', $to);

        $onRecord = [];
        $undated = 0;
        $graduates = HgeGraduate::query()->whereBetween('graduation_year', [$from, $to])
            ->selectRaw('graduation_year, graduation_date, count(*) as total')->groupBy('graduation_year', 'graduation_date')->get();

        foreach ($graduates as $row) {
            if ($row->graduation_date === null) {
                $undated += (int) $row->total;

                continue;
            }

            $key = (int) $row->graduation_year.'-'.(int) substr((string) $row->graduation_date, 5, 2);
            $onRecord[$key] = ($onRecord[$key] ?? 0) + (int) $row->total;
        }

        $processing = $this->byMonth(HgeApplication::query()->whereNull('approved_at')->whereBetween('application_date', [$start, $end]), 'application_date');
        $approved = $this->byMonth(HgeApplication::query()->whereBetween('approved_at', [$start, $end]), 'approved_at');

        $months = [];

        for ($year = $from; $year <= $to; $year++) {
            for ($month = 1; $month <= 12; $month++) {
                $months[] = [
                    'year' => $year,
                    'month' => $month,
                    'on_record' => $onRecord["$year-$month"] ?? 0,
                    'processing' => $processing["$year-$month"] ?? 0,
                    'approved' => $approved["$year-$month"] ?? 0,
                ];
            }
        }

        return ['months' => $months, 'undated' => $undated];
    }

    /**
     * Everything the dashboard shows for one year.
     *
     * @return array<string, mixed>
     */
    public function dashboard(int $year): array
    {
        $report = $this->report($year);
        $received = $this->receivedIn($year);

        // ON RECORD is the year's own graduates plus graduates of other years whose
        // application was received this year, so received + not yet applied = on record.
        $onRecord = $report['total_on_record'] + $received['other_applied'];

        return [
            'year' => $year,
            'on_record' => $onRecord,
            'year_graduates' => $report['total_on_record'],
            'applied' => $received['applied'],
            'approved' => $received['approved'],
            'processing' => $received['processing'],
            'other_applied' => $received['other_applied'],
            'other_approved' => $received['other_approved'],
            'other_processing' => $received['other_processing'],
            'not_yet_applied' => $onRecord - $received['applied'],
            'filing_rate' => self::rate($received['applied'], $onRecord),
            'processing_rate' => self::rate($received['processing'], $onRecord),
            'approved_rate' => self::rate($received['approved'], $onRecord),
            'tiers' => $this->honorTiers($year),
            'trend' => $this->monthly($year, $year),
            'schools' => self::byFilingRate($report['schools']),
        ];
    }

    /**
     * The last uploads, with the lists still waiting for records first.
     *
     * @return list<array{id: int, school: string, school_year: string, records: int, created_at: string|null, filename: string}>
     */
    public function recentUploads(int $limit = 10): array
    {
        return HgeUpload::query()->with('school')
            ->orderByRaw('(records_extracted = 0) desc')
            ->orderByRaw('case when records_extracted = 0 then created_at end asc')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit($limit)->get()
            ->map(fn (HgeUpload $upload) => [
                'id' => $upload->id,
                'school' => self::schoolDisplay($upload->school->school_name, $upload->school->campus),
                'school_id' => $upload->school_id,
                'school_year' => $upload->school_year,
                'records' => (int) $upload->records_extracted,
                'created_at' => $upload->created_at?->toIso8601String(),
                'filename' => $upload->original_filename,
            ])->all();
    }

    /**
     * Turns the download panel's choice into a graduation-year pair, or null when
     * it names nothing usable. "Range of years" counts back from the latest
     * graduation year on record, never earlier than the first.
     *
     * @param  list<int>  $years
     * @return array{0: int, 1: int}|null
     */
    public static function resolveRange(array $years, string $mode, ?int $year, ?string $range): ?array
    {
        if ($years === []) {
            return null;
        }

        $latest = max($years);
        $earliest = min($years);

        if ($mode === 'year') {
            return $year !== null && in_array($year, $years, true) ? [$year, $year] : null;
        }

        if ($range === 'all') {
            return [$earliest, $latest];
        }

        if (isset(self::RANGES[$range ?? ''])) {
            return [max($earliest, $latest - self::RANGES[$range] + 1), $latest];
        }

        return null;
    }

    public static function schoolDisplay(string $name, ?string $campus): string
    {
        $campus = trim((string) $campus);

        return $campus === '' ? $name : $name.'-'.$campus;
    }

    public static function rate(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<HgeApplication>  $query
     * @return array<string, int>
     */
    private function byMonth($query, string $column): array
    {
        $counts = [];

        foreach ($query->selectRaw("$column as day, count(*) as total")->groupBy($column)->get() as $row) {
            $key = (int) substr((string) $row->day, 0, 4).'-'.(int) substr((string) $row->day, 5, 2);
            $counts[$key] = ($counts[$key] ?? 0) + (int) $row->total;
        }

        return $counts;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\Hge\FilingReport;
use App\Support\Hge\ReportWorkbooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The HGE dashboard (admin only): filing overview, trend and school summary for
 * one year at a time, and the filing report download.
 */
class HgeDashboardController extends Controller
{
    public function index(Request $request, FilingReport $reports): Response
    {
        $years = $reports->dashboardYears();
        $requested = $request->integer('year');
        $year = in_array($requested, $years, true) ? $requested : ($years[0] ?? (int) date('Y'));

        return Inertia::render('Hge/Dashboard/Index', [
            'years' => $years,
            'graduationYears' => $reports->graduationYears(),
            'totals' => $reports->totals(),
            'year' => $reports->dashboard($year),
            'uploads' => $reports->recentUploads(10),
            'ranges' => array_keys(FilingReport::RANGES),
        ]);
    }

    /**
     * One year's figures, for the year slicer.
     */
    public function year(Request $request, FilingReport $reports): JsonResponse
    {
        $year = $request->validate(['year' => ['required', 'integer', 'between:1900,2200']])['year'];

        return response()->json($reports->dashboard((int) $year));
    }

    public function download(Request $request, FilingReport $reports): BinaryFileResponse
    {
        $request->validate([
            'mode' => ['required', 'in:year,range'],
            'year' => ['nullable', 'integer'],
            'range' => ['nullable', 'string', 'max:10'],
        ]);

        [$from, $to] = FilingReport::resolveRange(
            $reports->graduationYears(),
            $request->string('mode')->toString(),
            $request->filled('year') ? $request->integer('year') : null,
            $request->input('range'),
        ) ?? abort(422, 'Choose a graduation year or a range of years that has records.');

        $report = $reports->report($from, $to);
        $report['schools'] = FilingReport::byFilingRate($report['schools']);
        AuditLog::record('hge.report.downloaded', after: ['from' => $from, 'to' => $to]);

        return response()->download(
            ReportWorkbooks::filingReport($report, $from, $to),
            'APPLICATION_FILING_REPORT_'.($from === $to ? $from : "$from-$to").'.xlsx',
        )->deleteFileAfterSend();
    }
}

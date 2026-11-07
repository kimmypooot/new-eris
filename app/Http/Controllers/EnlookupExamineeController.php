<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportCsvRequest;
use App\Models\AuditLog;
use App\Models\EnlookupExaminee;
use App\Models\EnlookupSchedule;
use App\Support\Enlookup\ExamineeImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The examinees of one ENLOOKUP schedule, and the CSV import that fills it.
 */
class EnlookupExamineeController extends Controller
{
    private const SORTS = ['examinee_no', 'lname', 'fname', 'mname', 'date_birth'];

    public function index(Request $request, EnlookupSchedule $schedule): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'sort' => in_array($request->query('sort'), self::SORTS, true) ? $request->query('sort') : 'lname',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        // Examinee data is personal data: record who opened the list (not each search or page).
        if (! $request->hasAny(['page', 'search', 'sort'])) {
            AuditLog::record('enlookup.examinees.viewed', $schedule);
        }

        $examinees = $schedule->examinees()
            ->when($filters['search'] !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('examinee_no', 'like', '%'.$filters['search'].'%')
                ->orWhere('lname', 'like', '%'.$filters['search'].'%')
                ->orWhere('fname', 'like', '%'.$filters['search'].'%')
                ->orWhere('mname', 'like', '%'.$filters['search'].'%')))
            ->orderBy($filters['sort'], $filters['dir'])
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (EnlookupExaminee $examinee) => [
                'id' => $examinee->id,
                'examinee_no' => $examinee->examinee_no,
                'lname' => $examinee->lname,
                'fname' => $examinee->fname,
                'mname' => $examinee->mname,
                'date_birth' => $examinee->date_birth->toDateString(),
            ]);

        return Inertia::render('Enlookup/Examinees', [
            'schedule' => [
                'id' => $schedule->id,
                'exam_title' => $schedule->exam_title,
                'exam_date' => $schedule->exam_date->toDateString(),
                'status_label' => $schedule->status->label(),
                'status_tone' => $schedule->status->tone(),
            ],
            'examinees' => $examinees,
            'filters' => $filters,
        ]);
    }

    public function import(ImportCsvRequest $request, EnlookupSchedule $schedule, ExamineeImporter $importer): RedirectResponse
    {
        $result = $importer->import($schedule, $request->file('csv_file'), $request->user());

        AuditLog::record('enlookup.examinees.imported', $schedule, after: ['file' => $request->file('csv_file')->getClientOriginalName(), ...$result->toArray(), 'errors' => count($result->errors)]);

        return back()
            ->with('status', "Import complete. {$result->imported} record(s) processed.")
            ->with('import', $result->toArray());
    }
}

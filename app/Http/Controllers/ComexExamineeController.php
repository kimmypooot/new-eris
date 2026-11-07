<?php

namespace App\Http\Controllers;

use App\Http\Requests\ComexExamineeRequest;
use App\Http\Requests\ComexMoveRequest;
use App\Http\Requests\ComexReceiptRequest;
use App\Models\AuditLog;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use App\Support\Comex\Registration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The examinees of one COMEX date: adding, editing, recording the official
 * receipt, moving between dates, purging the unpaid, the history, the export.
 */
class ComexExamineeController extends Controller
{
    public function index(Request $request, ComexSchedule $schedule): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => in_array($request->query('status'), ['pending', 'paid'], true) ? $request->query('status') : '',
        ];

        // Personal data: record who opened the list (not each search or filter).
        if (! $request->hasAny(['search', 'status', 'page', 'history'])) {
            AuditLog::record('comex.examinees.viewed', $schedule);
        }

        $examinees = $schedule->examinees()
            ->when($filters['search'] !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', '%'.$filters['search'].'%')
                ->orWhere('email', 'like', '%'.$filters['search'].'%')
                ->orWhere('agency', 'like', '%'.$filters['search'].'%')
                ->orWhere('or_no', 'like', '%'.$filters['search'].'%')))
            ->when($filters['status'] === 'pending', fn ($query) => $query->whereNull('or_no'))
            ->when($filters['status'] === 'paid', fn ($query) => $query->whereNotNull('or_no'))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (ComexExaminee $examinee) => [
                'id' => $examinee->id,
                'name' => $examinee->name,
                'date_birth' => $examinee->date_birth->toDateString(),
                'age' => $examinee->date_birth->age,
                'email' => $examinee->email,
                'mobile_no' => $examinee->mobile_no,
                'agency' => $examinee->agency,
                'or_no' => $examinee->or_no,
                'or_date' => $examinee->or_date?->toDateString(),
                'action_officer' => $examinee->action_officer,
                'remarks' => $examinee->remarks,
            ]);

        $paid = $schedule->examinees()->whereNotNull('or_no')->count();

        return Inertia::render('Comex/Examinees', [
            'schedule' => [
                'id' => $schedule->id,
                'exam_date' => $schedule->exam_date->toDateString(),
                'exam_type_label' => $schedule->exam_type->label(),
                'total_slots' => $schedule->total_slots,
                'paid_count' => $paid,
                'available' => $schedule->availableSlots($paid),
            ],
            'examinees' => $examinees,
            'filters' => $filters,
            // Dates the selected examinees could move to.
            'moveTargets' => ComexSchedule::query()
                ->whereKeyNot($schedule->id)
                ->whereDate('exam_date', '>=', today())
                ->withCount(['examinees as paid_count' => fn ($query) => $query->whereNotNull('or_no')])
                ->orderBy('exam_date')
                ->get()
                ->map(fn (ComexSchedule $target) => [
                    'value' => $target->id,
                    'label' => $target->exam_date->format('F j, Y').' ('.$target->exam_type->label().', '.$target->availableSlots($target->paid_count).' slots left)',
                ]),
            'history' => Inertia::optional(fn () => ComexExaminee::query()
                ->whereKey($request->integer('history'))
                ->where('schedule_id', $schedule->id)
                ->firstOrFail()
                ->history()
                ->with('user:id,name')
                ->get()
                ->map(fn (AuditLog $log) => [
                    'id' => $log->id,
                    'at' => $log->created_at->toDateTimeString(),
                    'action' => $log->action,
                    'by' => $log->user?->name,
                    'detail' => collect($log->after ?? [])->map(fn ($value, $key) => "{$key}: ".(is_array($value) ? json_encode($value) : $value))->implode(', '),
                ])),
        ]);
    }

    public function store(ComexExamineeRequest $request, ComexSchedule $schedule, Registration $registration): RedirectResponse
    {
        $registration->add($schedule, $request->validated(), $request->user());

        return back()->with('status', 'Examinee added.');
    }

    public function update(ComexExamineeRequest $request, ComexExaminee $examinee): RedirectResponse
    {
        $before = $examinee->only('name', 'date_birth', 'email', 'mobile_no', 'agency', 'remarks');
        $examinee->fill($request->validated());

        if (! $examinee->isDirty()) {
            return back()->with('error', 'No changes have been made to the examinee.');
        }

        $examinee->action_officer = $request->user()->username;
        $examinee->save();
        AuditLog::record('comex.examinee.updated', $examinee, before: $before, after: $request->validated());

        return back()->with('status', 'Examinee updated.');
    }

    public function destroy(ComexExaminee $examinee): RedirectResponse
    {
        $examinee->delete();
        AuditLog::record('comex.examinee.deleted', $examinee, before: ['name' => $examinee->name, 'schedule_id' => $examinee->schedule_id]);

        return back()->with('status', 'Examinee deleted.');
    }

    public function receipt(ComexReceiptRequest $request, ComexExaminee $examinee, Registration $registration): RedirectResponse
    {
        $emailed = $registration->recordReceipt($examinee, $request->validated('or_no'), $request->validated('or_date'), $request->user());

        return back()->with('status', match ($emailed) {
            true => 'Official receipt recorded and the confirmation email sent.',
            false => 'Official receipt recorded, but the confirmation email could not be sent.',
            null => 'Official receipt updated.',
        });
    }

    public function move(ComexMoveRequest $request, ComexSchedule $schedule, Registration $registration): RedirectResponse
    {
        $moved = $registration->move($schedule, $request->validated('examinee_ids'), ComexSchedule::findOrFail($request->validated('to_schedule_id')), $request->user());

        return back()->with('status', "{$moved} examinee(s) moved to the new schedule.");
    }

    public function purge(Request $request, ComexSchedule $schedule, Registration $registration): RedirectResponse
    {
        $deleted = $registration->purgeUnpaid($schedule, $request->user());

        return $deleted > 0
            ? back()->with('status', "Purged {$deleted} unpaid examinee(s).")
            : back()->with('error', 'No unpaid examinees (blank OR numbers) found for this date.');
    }

    /**
     * The date's examinees as a CSV that opens in Excel.
     */
    public function export(ComexSchedule $schedule): StreamedResponse
    {
        AuditLog::record('comex.examinees.exported', $schedule);

        return response()->streamDownload(function () use ($schedule) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Full Name', 'Date of Birth', 'Age', 'Email', 'Contact No.', 'Agency', 'OR No.', 'Date of OR', 'Action Officer', 'Remarks'], ',', '"', '');

            $schedule->examinees()->orderBy('name')->each(fn (ComexExaminee $examinee) => fputcsv($out, [
                $examinee->name, $examinee->date_birth->toDateString(), $examinee->date_birth->age, $examinee->email, $examinee->mobile_no,
                $examinee->agency, $examinee->or_no, $examinee->or_date?->toDateString(), $examinee->action_officer, $examinee->remarks,
            ], ',', '"', ''));

            fclose($out);
        }, 'COMEX examinees '.$schedule->exam_date->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

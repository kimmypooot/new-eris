<?php

namespace App\Http\Controllers;

use App\Enums\ComexExamType;
use App\Http\Requests\ComexScheduleRequest;
use App\Models\AuditLog;
use App\Models\ComexSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * COMEX management: the examination dates, their slots, and the yearly report.
 */
class ComexScheduleController extends Controller
{
    public function index(): Response
    {
        $schedules = fn () => ComexSchedule::query()
            ->withCount(['examinees as registered_count', 'examinees as paid_count' => fn ($query) => $query->whereNotNull('or_no')]);

        $row = fn (ComexSchedule $schedule) => [
            'id' => $schedule->id,
            'exam_date' => $schedule->exam_date->toDateString(),
            'exam_type' => $schedule->exam_type->value,
            'exam_type_label' => $schedule->exam_type->label(),
            'total_slots' => $schedule->total_slots,
            'registered_count' => $schedule->registered_count,
            'paid_count' => $schedule->paid_count,
            'pending_count' => $schedule->registered_count - $schedule->paid_count,
            'available' => $schedule->availableSlots($schedule->paid_count),
            'remarks' => $schedule->remarks,
            'published' => $schedule->published,
        ];

        return Inertia::render('Comex/Schedules', [
            'upcoming' => $schedules()->whereDate('exam_date', '>=', today())->orderBy('exam_date')->get()->map($row),
            'past' => $schedules()->whereDate('exam_date', '<', today())->orderByDesc('exam_date')->paginate(10, pageName: 'past')->through($row),
            'types' => array_map(fn (ComexExamType $type) => ['value' => $type->value, 'label' => $type->label()], ComexExamType::cases()),
        ]);
    }

    public function store(ComexScheduleRequest $request): RedirectResponse
    {
        $schedule = ComexSchedule::create([...$request->validated(), 'created_by' => $request->user()->id]);
        AuditLog::record('comex.schedule.created', $schedule, after: $request->validated());

        return back()->with('status', 'COMEX schedule added.');
    }

    public function update(ComexScheduleRequest $request, ComexSchedule $schedule): RedirectResponse
    {
        $before = $schedule->only('exam_date', 'exam_type', 'total_slots', 'remarks');
        $schedule->update($request->validated());
        AuditLog::record('comex.schedule.updated', $schedule, before: $before, after: $request->validated());

        return back()->with('status', 'COMEX schedule updated.');
    }

    public function publish(Request $request, ComexSchedule $schedule): RedirectResponse
    {
        $schedule->update(['published' => $request->boolean('published')]);
        AuditLog::record($schedule->published ? 'comex.schedule.published' : 'comex.schedule.unpublished', $schedule);

        return back()->with('status', $schedule->published ? 'Published to COMEXAMS.' : 'Taken down from COMEXAMS.');
    }

    public function destroy(ComexSchedule $schedule): RedirectResponse
    {
        if ($schedule->examinees()->exists()) {
            return back()->with('error', 'This date still has examinees. Move them to another date, or purge the unpaid ones, first.');
        }

        $schedule->delete();
        AuditLog::record('comex.schedule.deleted', $schedule, before: ['exam_date' => $schedule->exam_date->toDateString()]);

        return back()->with('status', 'COMEX schedule deleted.');
    }

    /**
     * Schedules, slots and registrations of one year, with totals.
     */
    public function report(Request $request): Response
    {
        $years = ComexSchedule::query()->pluck('exam_date')->map(fn ($date) => (int) $date->format('Y'))->unique()->sortDesc()->values();
        $year = $years->contains((int) $request->query('year')) ? (int) $request->query('year') : ($years->first() ?? (int) today()->year);

        $rows = ComexSchedule::query()
            ->whereBetween('exam_date', ["{$year}-01-01", "{$year}-12-31"])
            ->withCount(['examinees as registered_count', 'examinees as paid_count' => fn ($query) => $query->whereNotNull('or_no')])
            ->orderBy('exam_date')
            ->get()
            ->map(fn (ComexSchedule $schedule) => [
                'id' => $schedule->id,
                'exam_date' => $schedule->exam_date->toDateString(),
                'exam_type_label' => $schedule->exam_type->label(),
                'total_slots' => $schedule->total_slots,
                'registered_count' => $schedule->registered_count,
                'paid_count' => $schedule->paid_count,
                'unpaid_count' => $schedule->registered_count - $schedule->paid_count,
                'available' => $schedule->availableSlots($schedule->paid_count),
            ]);

        return Inertia::render('Comex/Report', [
            'year' => $year,
            'years' => $years->all() ?: [$year],
            'rows' => $rows,
            'totals' => [
                'schedules' => $rows->count(),
                'total_slots' => $rows->sum('total_slots'),
                'registered' => $rows->sum('registered_count'),
                'paid' => $rows->sum('paid_count'),
                'unpaid' => $rows->sum('unpaid_count'),
            ],
        ]);
    }
}

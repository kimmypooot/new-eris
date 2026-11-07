<?php

namespace App\Http\Controllers;

use App\Enums\ScheduleStatus;
use App\Http\Requests\ScheduleRequest;
use App\Models\AuditLog;
use App\Models\EnlookupSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ENLOOKUP examination schedules: the list, adding and editing, and deleting
 * (which deletes the schedule's examinees too, as the legacy app did).
 */
class EnlookupScheduleController extends Controller
{
    private const SORTS = ['exam_title', 'exam_date', 'created_at', 'status', 'examinees_count'];

    public function index(Request $request): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'sort' => in_array($request->query('sort'), self::SORTS, true) ? $request->query('sort') : 'exam_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $schedules = EnlookupSchedule::query()
            ->withCount('examinees')
            ->when($filters['search'] !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('exam_title', 'like', '%'.$filters['search'].'%')
                ->orWhere('status', 'like', '%'.$filters['search'].'%')))
            ->orderBy($filters['sort'], $filters['dir'])
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString()
            ->through(fn (EnlookupSchedule $schedule) => [
                'id' => $schedule->id,
                'exam_title' => $schedule->exam_title,
                'exam_date' => $schedule->exam_date->toDateString(),
                'uploaded' => $schedule->created_at->toDateString(),
                'status' => $schedule->status->value,
                'status_label' => $schedule->status->label(),
                'status_tone' => $schedule->status->tone(),
                'examinees_count' => $schedule->examinees_count,
            ]);

        return Inertia::render('Enlookup/Index', [
            'schedules' => $schedules,
            'filters' => $filters,
            'statuses' => array_map(fn (ScheduleStatus $status) => ['value' => $status->value, 'label' => $status->label()], ScheduleStatus::cases()),
        ]);
    }

    public function store(ScheduleRequest $request): RedirectResponse
    {
        $schedule = EnlookupSchedule::create([...$request->validated(), 'created_by' => $request->user()->id]);
        AuditLog::record('enlookup.schedule.created', $schedule, after: $request->validated());

        return back()->with('status', 'Examination schedule added.');
    }

    public function update(ScheduleRequest $request, EnlookupSchedule $schedule): RedirectResponse
    {
        $before = $schedule->only('exam_title', 'exam_date', 'status');
        $schedule->update($request->validated());
        AuditLog::record('enlookup.schedule.updated', $schedule, before: $before, after: $request->validated());

        return back()->with('status', 'Examination schedule updated.');
    }

    public function destroy(EnlookupSchedule $schedule): RedirectResponse
    {
        $examinees = $schedule->examinees()->count();
        $schedule->delete();
        AuditLog::record('enlookup.schedule.deleted', $schedule, before: ['exam_title' => $schedule->exam_title, 'examinees' => $examinees]);

        return back()->with('status', "Schedule \"{$schedule->exam_title}\" deleted.");
    }
}

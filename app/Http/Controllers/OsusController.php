<?php

namespace App\Http\Controllers;

use App\Models\OsusRequest;
use App\Models\OsusTakeoverNotification;
use App\Models\OsusTask;
use App\Support\OsusAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * OSUS: the tasks the data tools work on, who holds each, and the requests,
 * takeovers and notices that move a task between people. The tools
 * themselves plug in as they are ported.
 */
class OsusController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $tasks = OsusTask::query()
            ->with(['editor:id,name', 'permissionOwner:id,name'])
            ->latest('updated_at')
            ->limit(200)
            ->get()
            ->map(fn (OsusTask $task) => [
                'id' => $task->id,
                'label' => $task->label,
                'module' => $task->module,
                'stage' => $task->stage,
                'row_count' => $task->row_count,
                'editor' => $task->editor?->name,
                'owner' => $task->permissionOwner?->name,
                'mine' => $task->ownerId() === $user->id,
                'has_pending_request' => $task->requests()->where('requester_id', $user->id)->where('status', OsusRequest::PENDING)->exists(),
                'updated_at' => $task->updated_at->toIso8601String(),
            ]);

        $incoming = OsusRequest::query()
            ->with(['task:id,label,module', 'requester:id,name'])
            ->where('target_owner_id', $user->id)
            ->where('status', OsusRequest::PENDING)
            ->latest()
            ->get()
            ->map(fn (OsusRequest $row) => [
                'id' => $row->id,
                'task' => $row->task->label,
                'module' => $row->task->module,
                'requester' => $row->requester->name,
                'reason' => $row->reason,
                'requested_at' => $row->created_at->toIso8601String(),
            ]);

        $answers = OsusRequest::query()
            ->with(['task:id,label', 'decidedBy:id,name'])
            ->where('requester_id', $user->id)
            ->whereIn('status', [OsusRequest::APPROVED, OsusRequest::DENIED])
            ->where('notified', false)
            ->latest('decided_at')
            ->get()
            ->map(fn (OsusRequest $row) => [
                'id' => $row->id,
                'task' => $row->task->label,
                'status' => $row->status,
                'by' => $row->decidedBy?->name,
                'reason' => $row->denial_reason,
            ]);

        $transfers = OsusRequest::query()
            ->with(['task:id,label', 'requester:id,name', 'decidedBy:id,name'])
            ->where('previous_editor_id', $user->id)
            ->where('status', OsusRequest::APPROVED)
            ->where('transfer_notified', false)
            ->get()
            ->map(fn (OsusRequest $row) => [
                'id' => $row->id,
                'task' => $row->task->label,
                'to' => $row->requester->name,
            ]);

        $takeovers = OsusTakeoverNotification::query()
            ->with(['task:id,label', 'takenBy:id,name'])
            ->where('target_owner_id', $user->id)
            ->where('notified', false)
            ->get()
            ->map(fn (OsusTakeoverNotification $row) => [
                'id' => $row->id,
                'task' => $row->task->label,
                'by' => $row->takenBy->name,
            ]);

        return Inertia::render('Osus/Index', [
            'tasks' => $tasks,
            'incoming' => $incoming,
            'answers' => $answers,
            'transfers' => $transfers,
            'takeovers' => $takeovers,
        ]);
    }

    public function requestAccess(Request $request, OsusTask $task, OsusAccess $access): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $access->request($request->user(), $task, $data['reason']);

        return back()->with('status', 'Access requested. The owner will be told.');
    }

    public function decide(Request $request, OsusRequest $osusRequest, OsusAccess $access): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:grant,deny'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $access->decide($request->user(), $osusRequest, $data['decision'] === 'grant', $data['reason'] ?? null);

        return back()->with('status', $data['decision'] === 'grant' ? 'Access granted.' : 'Request denied.');
    }

    public function takeOver(Request $request, OsusTask $task, OsusAccess $access): RedirectResponse
    {
        $access->takeOver($request->user(), $task);

        return back()->with('status', 'You now hold this task. Its owner will be told.');
    }

    public function markIdle(Request $request, OsusTask $task, OsusAccess $access): RedirectResponse
    {
        $access->markIdle($request->user(), $task);

        return back()->with('status', 'Task marked idle.');
    }

    /**
     * The user has seen their notices; they are not shown again.
     */
    public function acknowledge(Request $request): RedirectResponse
    {
        $user = $request->user();

        OsusRequest::where('requester_id', $user->id)->whereIn('status', [OsusRequest::APPROVED, OsusRequest::DENIED])->update(['notified' => true]);
        OsusRequest::where('previous_editor_id', $user->id)->update(['transfer_notified' => true]);
        OsusTakeoverNotification::where('target_owner_id', $user->id)->update(['notified' => true]);

        return back();
    }
}

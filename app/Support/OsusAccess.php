<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\OsusRequest;
use App\Models\OsusTakeoverNotification;
use App\Models\OsusTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who may edit an OSUS task, and how that passes from one person to another:
 * a request the owner grants or denies, or an administrator's takeover.
 */
class OsusAccess
{
    /**
     * Asks the task's owner for the right to edit it.
     */
    public function request(User $requester, OsusTask $task, string $reason): OsusRequest
    {
        $ownerId = $task->ownerId();

        if ($ownerId === null || $ownerId === $requester->id) {
            throw ValidationException::withMessages(['task' => 'You can already edit this task, or it has no owner to ask.']);
        }

        if ($task->requests()->where('requester_id', $requester->id)->where('status', OsusRequest::PENDING)->exists()) {
            throw ValidationException::withMessages(['task' => 'You already have a pending request for this task.']);
        }

        $request = $task->requests()->create([
            'requester_id' => $requester->id,
            'target_owner_id' => $ownerId,
            'reason' => $reason,
            'status' => OsusRequest::PENDING,
        ]);

        AuditLog::record('osus.access_requested', $task, after: ['request' => $request->id], user: $requester);

        return $request;
    }

    /**
     * The owner's answer. A grant moves the task to the requester and tells
     * the previous editor; a denial keeps its reason for the requester.
     */
    public function decide(User $owner, OsusRequest $request, bool $grant, ?string $denialReason = null): void
    {
        if ($request->target_owner_id !== $owner->id) {
            abort(403, 'This request is not assigned to you.');
        }

        DB::transaction(function () use ($owner, $request, $grant, $denialReason): void {
            $request = OsusRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($request->status !== OsusRequest::PENDING) {
                throw ValidationException::withMessages(['request' => 'This request was already answered.']);
            }

            $task = $request->task;
            $previousEditorId = $task->editor_id ?? $task->permission_owner_id;
            $displaced = $grant && $previousEditorId !== null && $previousEditorId !== $request->requester_id;

            if ($grant) {
                $task->update(['editor_id' => $request->requester_id, 'permission_owner_id' => $request->requester_id, 'active' => false]);
            }

            $request->update([
                'status' => $grant ? OsusRequest::APPROVED : OsusRequest::DENIED,
                'decided_by_id' => $owner->id,
                'decided_at' => now(),
                'denial_reason' => $grant ? null : ($denialReason ?: 'No reason provided'),
                'previous_editor_id' => $displaced ? $previousEditorId : null,
                'transfer_notified' => ! $displaced,
                'notified' => false,
            ]);

            AuditLog::record($grant ? 'osus.access_granted' : 'osus.access_denied', $task, after: ['request' => $request->id], user: $owner);
        });
    }

    /**
     * An administrator takes a task over without asking; its owner is told.
     */
    public function takeOver(User $admin, OsusTask $task): void
    {
        if (! $admin->isAdmin()) {
            abort(403, 'Only an administrator can take over a task.');
        }

        $ownerId = $task->ownerId();

        if ($ownerId === $admin->id) {
            return;
        }

        $task->update(['editor_id' => $admin->id, 'permission_owner_id' => $admin->id, 'active' => false]);

        if ($ownerId !== null) {
            OsusTakeoverNotification::create(['osus_task_id' => $task->id, 'target_owner_id' => $ownerId, 'taken_by_id' => $admin->id]);
        }

        AuditLog::record('osus.task_taken_over', $task, before: ['owner' => $ownerId], user: $admin);
    }

    /**
     * Closes a task: it is no longer open in a tool. Ownership stays, so
     * others still have to ask for it. Only its holder, or an administrator, may.
     */
    public function markIdle(User $user, OsusTask $task): void
    {
        if (! $user->isAdmin() && $task->ownerId() !== $user->id) {
            abort(403, 'Only the holder of a task can mark it idle.');
        }

        $task->update(['active' => false, 'editor_id' => null, 'stage' => 'idle']);

        AuditLog::record('osus.task_idle', $task, user: $user);
    }
}

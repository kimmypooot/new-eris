<?php

namespace App\Http\Controllers\Concerns;

use App\Models\OsusTask;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

/**
 * What every OSUS tool does with the task it works on: open it for its holder
 * (or for anyone if nobody holds it), and refuse everyone else. A tool names
 * its module and the route of its task list.
 */
trait HoldsOsusTasks
{
    abstract private function module(): string;

    abstract private function indexRoute(): string;

    /**
     * Opens the task for its holder, or for anyone if nobody holds it. Anyone
     * else is sent back to the list to ask the holder for access.
     */
    private function claim(User $user, OsusTask $task): ?RedirectResponse
    {
        $ownerId = $task->ownerId();

        if ($ownerId !== null && $ownerId !== $user->id) {
            $holder = $task->permissionOwner ?? $task->editor;

            return to_route($this->indexRoute())->withErrors(['task' => ($holder?->name ?? 'Someone else').' holds this task. Ask for access on the OSUS page.']);
        }

        $task->update(['editor_id' => $user->id, 'permission_owner_id' => $user->id, 'active' => true, 'stage' => 'working']);

        return null;
    }

    private function authorizeHolder(User $user, OsusTask $task): void
    {
        abort_unless($task->ownerId() === $user->id, 403, 'You do not hold this task.');
    }

    private function belongsToTool(OsusTask $task): void
    {
        abort_unless($task->module === $this->module(), 404);
    }
}

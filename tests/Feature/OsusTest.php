<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OsusRequest;
use App\Models\OsusTakeoverNotification;
use App\Models\OsusTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OsusTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_admin_can_open_osus(): void
    {
        $this->actingAs(User::factory()->create())->get('/osus')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/osus')->assertOk();
    }

    public function test_a_request_goes_to_the_owner_and_cannot_be_repeated(): void
    {
        $owner = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($owner)->create();

        $this->actingAs($other)->post("/osus/tasks/{$task->id}/request", ['reason' => 'Need to finish it'])->assertRedirect();

        $this->assertDatabaseHas('osus_requests', ['osus_task_id' => $task->id, 'requester_id' => $other->id, 'target_owner_id' => $owner->id, 'status' => 'pending']);

        $this->actingAs($other)->post("/osus/tasks/{$task->id}/request", ['reason' => 'Again'])->assertSessionHasErrors('task');
        $this->assertSame(1, OsusRequest::count());
    }

    public function test_the_holder_cannot_request_their_own_task(): void
    {
        $owner = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($owner)->create();

        $this->actingAs($owner)->post("/osus/tasks/{$task->id}/request", ['reason' => 'x'])->assertSessionHasErrors('task');
    }

    public function test_a_grant_moves_the_task_and_tells_the_previous_editor(): void
    {
        $owner = User::factory()->admin()->create();
        $requester = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($owner)->create();
        $request = OsusRequest::create(['osus_task_id' => $task->id, 'requester_id' => $requester->id, 'target_owner_id' => $owner->id, 'reason' => 'x']);

        $this->actingAs($owner)->post("/osus/requests/{$request->id}/decide", ['decision' => 'grant'])->assertRedirect();

        $task->refresh();
        $request->refresh();
        $this->assertSame($requester->id, $task->editor_id);
        $this->assertSame($requester->id, $task->permission_owner_id);
        $this->assertSame('approved', $request->status);
        $this->assertSame($owner->id, $request->previous_editor_id);
        $this->assertFalse($request->transfer_notified);
        $this->assertTrue(AuditLog::where('action', 'osus.access_granted')->exists());
    }

    public function test_a_denial_keeps_the_task_and_its_reason(): void
    {
        $owner = User::factory()->admin()->create();
        $requester = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($owner)->create();
        $request = OsusRequest::create(['osus_task_id' => $task->id, 'requester_id' => $requester->id, 'target_owner_id' => $owner->id, 'reason' => 'x']);

        $this->actingAs($owner)->post("/osus/requests/{$request->id}/decide", ['decision' => 'deny', 'reason' => 'Still working'])->assertRedirect();

        $this->assertSame($owner->id, $task->refresh()->editor_id);
        $this->assertSame('denied', $request->refresh()->status);
        $this->assertSame('Still working', $request->denial_reason);
    }

    public function test_only_the_target_owner_answers_and_only_once(): void
    {
        $owner = User::factory()->admin()->create();
        $requester = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($owner)->create();
        $request = OsusRequest::create(['osus_task_id' => $task->id, 'requester_id' => $requester->id, 'target_owner_id' => $owner->id, 'reason' => 'x']);

        $this->actingAs($requester)->post("/osus/requests/{$request->id}/decide", ['decision' => 'grant'])->assertForbidden();
        $this->actingAs($owner)->post("/osus/requests/{$request->id}/decide", ['decision' => 'deny'])->assertRedirect();
        $this->actingAs($owner)->post("/osus/requests/{$request->id}/decide", ['decision' => 'grant'])->assertSessionHasErrors('request');

        $this->assertSame($owner->id, $task->refresh()->editor_id);
    }

    public function test_a_takeover_notifies_the_owner(): void
    {
        $owner = User::factory()->admin()->create();
        $admin = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($owner)->create();

        $this->actingAs($admin)->post("/osus/tasks/{$task->id}/take-over")->assertRedirect();

        $this->assertSame($admin->id, $task->refresh()->editor_id);
        $this->assertDatabaseHas('osus_takeover_notifications', ['osus_task_id' => $task->id, 'target_owner_id' => $owner->id, 'taken_by_id' => $admin->id, 'notified' => false]);
    }

    public function test_notices_are_shown_once_then_dismissed(): void
    {
        $owner = User::factory()->admin()->create();
        $admin = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($owner)->create();
        OsusTakeoverNotification::create(['osus_task_id' => $task->id, 'target_owner_id' => $owner->id, 'taken_by_id' => $admin->id]);

        $this->actingAs($owner)->get('/osus')->assertInertia(fn ($page) => $page->has('takeovers', 1));
        $this->actingAs($owner)->post('/osus/notices/acknowledge');
        $this->actingAs($owner)->get('/osus')->assertInertia(fn ($page) => $page->has('takeovers', 0));
    }

    public function test_marking_idle_releases_the_editor_and_is_logged(): void
    {
        $owner = User::factory()->admin()->create();
        $task = OsusTask::factory()->heldBy($owner)->create();

        $this->actingAs($owner)->post("/osus/tasks/{$task->id}/idle")->assertRedirect();

        $task->refresh();
        $this->assertNull($task->editor_id);
        $this->assertSame('idle', $task->stage);
        $this->assertFalse($task->active);
        $this->assertTrue(AuditLog::where('action', 'osus.task_idle')->exists());
    }
}

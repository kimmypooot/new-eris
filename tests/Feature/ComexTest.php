<?php

namespace Tests\Feature;

use App\Mail\ComexConfirmation;
use App\Models\AuditLog;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ComexTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private function signIn(): static
    {
        $this->user = User::factory()->create();

        return $this->actingAs($this->user);
    }

    /**
     * @return array<string, mixed>
     */
    private function person(array $overrides = []): array
    {
        return [
            'name' => 'Juan Dela Cruz',
            'date_birth' => '1990-02-03',
            'email' => 'juan@example.com',
            'mobile_no' => '09171234567',
            'agency' => 'DepEd Leyte',
            'remarks' => null,
            ...$overrides,
        ];
    }

    public function test_both_roles_can_open_comex_and_it_needs_a_sign_in(): void
    {
        $this->get('/comex/schedules')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/comex/schedules')->assertOk();
        $this->actingAs(User::factory()->admin()->create())->get('/comex/schedules')->assertOk();
    }

    public function test_the_list_splits_upcoming_from_past_and_counts_slots_from_paid_examinees(): void
    {
        $upcoming = ComexSchedule::factory()->create(['total_slots' => 5]);
        ComexSchedule::factory()->past()->create();
        ComexExaminee::factory()->paid()->count(2)->create(['schedule_id' => $upcoming->id]);
        ComexExaminee::factory()->create(['schedule_id' => $upcoming->id]);

        $this->signIn()->get('/comex/schedules')
            ->assertInertia(fn ($page) => $page
                ->component('Comex/Schedules')
                ->has('upcoming', 1)
                ->where('upcoming.0.paid_count', 2)
                ->where('upcoming.0.pending_count', 1)
                ->where('upcoming.0.available', 3)
                ->has('past.data', 1));
    }

    public function test_a_schedule_is_added_edited_published_and_deleted(): void
    {
        $this->signIn();

        $this->post('/comex/schedules', ['exam_date' => '2026-12-06', 'exam_type' => 'professional', 'total_slots' => 40, 'remarks' => 'Palo'])->assertSessionHasNoErrors();
        $schedule = ComexSchedule::sole();

        $this->put("/comex/schedules/{$schedule->id}", ['exam_date' => '2026-12-06', 'exam_type' => 'subprofessional', 'total_slots' => 50, 'remarks' => null])->assertSessionHasNoErrors();
        $this->assertSame(50, $schedule->fresh()->total_slots);

        $this->patch("/comex/schedules/{$schedule->id}/publish", ['published' => false]);
        $this->assertFalse($schedule->fresh()->published);

        $this->delete("/comex/schedules/{$schedule->id}");
        $this->assertSame(0, ComexSchedule::count());
    }

    public function test_a_date_is_unique_and_slots_cannot_drop_below_the_paid_examinees(): void
    {
        $schedule = ComexSchedule::factory()->create(['exam_date' => '2026-12-06', 'total_slots' => 10]);
        ComexExaminee::factory()->paid()->count(3)->create(['schedule_id' => $schedule->id]);
        $this->signIn();

        $this->post('/comex/schedules', ['exam_date' => '2026-12-06', 'exam_type' => 'professional', 'total_slots' => 10])->assertSessionHasErrors('exam_date');
        $this->put("/comex/schedules/{$schedule->id}", ['exam_date' => '2026-12-06', 'exam_type' => 'professional', 'total_slots' => 2])->assertSessionHasErrors('total_slots');
        $this->put("/comex/schedules/{$schedule->id}", ['exam_date' => '2026-12-06', 'exam_type' => 'professional', 'total_slots' => 3])->assertSessionHasNoErrors();
    }

    public function test_a_schedule_with_examinees_cannot_be_deleted(): void
    {
        $schedule = ComexSchedule::factory()->create();
        ComexExaminee::factory()->create(['schedule_id' => $schedule->id]);

        $this->signIn()->delete("/comex/schedules/{$schedule->id}")->assertSessionHas('error');

        $this->assertSame(1, ComexSchedule::count());
    }

    public function test_an_examinee_is_added_once_and_only_while_slots_remain(): void
    {
        $schedule = ComexSchedule::factory()->create(['total_slots' => 1]);
        $this->signIn();

        $this->post("/comex/schedules/{$schedule->id}/examinees", $this->person())->assertSessionHasNoErrors();
        $this->assertSame($this->user->username, ComexExaminee::sole()->action_officer);

        $this->post("/comex/schedules/{$schedule->id}/examinees", $this->person())->assertSessionHasErrors(['name' => 'An examinee with the same name and date of birth already exists.']);

        // The slot is held once the receipt is in, then there is no room for another.
        ComexExaminee::sole()->update(['or_no' => '123', 'or_date' => now()]);
        $this->post("/comex/schedules/{$schedule->id}/examinees", $this->person(['name' => 'Ana Reyes']))->assertSessionHasErrors('name');
        $this->assertSame(1, ComexExaminee::count());
    }

    public function test_an_examinee_is_edited_and_an_unchanged_edit_is_refused(): void
    {
        $examinee = ComexExaminee::factory()->create($this->person());
        $this->signIn();

        $this->put("/comex/examinees/{$examinee->id}", $this->person())->assertSessionHas('error', 'No changes have been made to the examinee.');
        $this->put("/comex/examinees/{$examinee->id}", $this->person(['agency' => 'DepEd Tacloban']))->assertSessionHasNoErrors();

        $this->assertSame('DepEd Tacloban', $examinee->fresh()->agency);
        $this->assertTrue(AuditLog::where('action', 'comex.examinee.updated')->exists());
    }

    public function test_recording_a_receipt_confirms_the_slot_and_emails_once(): void
    {
        Mail::fake();
        $schedule = ComexSchedule::factory()->create(['total_slots' => 2]);
        $examinee = ComexExaminee::factory()->create(['schedule_id' => $schedule->id, 'email' => 'juan@example.com']);
        $this->signIn();

        $this->post("/comex/examinees/{$examinee->id}/receipt", ['or_no' => '0012345', 'or_date' => now()->toDateString()])->assertSessionHasNoErrors();

        $this->assertTrue($examinee->fresh()->isPaid());
        $this->assertSame(1, $schedule->availableSlots());
        Mail::assertSent(ComexConfirmation::class, fn ($mail) => $mail->hasTo('juan@example.com'));

        // Correcting the receipt later does not email again.
        $this->post("/comex/examinees/{$examinee->id}/receipt", ['or_no' => '0012346', 'or_date' => now()->toDateString()]);
        Mail::assertSent(ComexConfirmation::class, 1);
        $this->assertSame('0012346', $examinee->fresh()->or_no);
    }

    public function test_a_receipt_is_refused_when_the_date_is_full(): void
    {
        Mail::fake();
        $schedule = ComexSchedule::factory()->create(['total_slots' => 1]);
        ComexExaminee::factory()->paid()->create(['schedule_id' => $schedule->id]);
        $waiting = ComexExaminee::factory()->create(['schedule_id' => $schedule->id]);

        $this->signIn()->post("/comex/examinees/{$waiting->id}/receipt", ['or_no' => '9', 'or_date' => now()->toDateString()])->assertSessionHasErrors('or_no');

        $this->assertFalse($waiting->fresh()->isPaid());
        Mail::assertNothingSent();
    }

    public function test_a_failed_email_does_not_undo_the_receipt(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $examinee = ComexExaminee::factory()->create();

        $this->signIn()->post("/comex/examinees/{$examinee->id}/receipt", ['or_no' => '1', 'or_date' => now()->toDateString()])
            ->assertSessionHas('status', 'Official receipt recorded, but the confirmation email could not be sent.');

        $this->assertTrue($examinee->fresh()->isPaid());
    }

    public function test_examinees_move_to_a_date_with_room_for_the_paid_ones(): void
    {
        $from = ComexSchedule::factory()->create();
        $roomy = ComexSchedule::factory()->create(['total_slots' => 5]);
        $full = ComexSchedule::factory()->create(['total_slots' => 1]);
        ComexExaminee::factory()->paid()->create(['schedule_id' => $full->id]);
        $paid = ComexExaminee::factory()->paid()->create(['schedule_id' => $from->id]);
        $pending = ComexExaminee::factory()->create(['schedule_id' => $from->id]);
        $this->signIn();

        $this->post("/comex/schedules/{$from->id}/move", ['examinee_ids' => [$paid->id], 'to_schedule_id' => $full->id])->assertSessionHasErrors('to_schedule_id');
        $this->assertSame($from->id, $paid->fresh()->schedule_id);

        $this->post("/comex/schedules/{$from->id}/move", ['examinee_ids' => [$paid->id, $pending->id], 'to_schedule_id' => $roomy->id])->assertSessionHasNoErrors();
        $this->assertSame($roomy->id, $paid->fresh()->schedule_id);
        $this->assertSame($roomy->id, $pending->fresh()->schedule_id);
        $this->assertSame(2, AuditLog::where('action', 'comex.examinee.moved')->count());
    }

    public function test_only_examinees_of_the_date_can_be_moved_and_not_to_the_same_date(): void
    {
        $from = ComexSchedule::factory()->create();
        $other = ComexExaminee::factory()->create();
        $this->signIn();

        $this->post("/comex/schedules/{$from->id}/move", ['examinee_ids' => [$other->id], 'to_schedule_id' => ComexSchedule::factory()->create()->id])->assertSessionHasErrors('examinee_ids.0');
        $this->post("/comex/schedules/{$from->id}/move", ['examinee_ids' => [], 'to_schedule_id' => $from->id])->assertSessionHasErrors(['examinee_ids', 'to_schedule_id']);
    }

    public function test_purging_deletes_only_the_unpaid(): void
    {
        $schedule = ComexSchedule::factory()->create();
        ComexExaminee::factory()->paid()->create(['schedule_id' => $schedule->id]);
        ComexExaminee::factory()->count(2)->create(['schedule_id' => $schedule->id]);
        $this->signIn();

        $this->delete("/comex/schedules/{$schedule->id}/unpaid")->assertSessionHas('status', 'Purged 2 unpaid examinee(s).');
        $this->assertSame(1, $schedule->examinees()->count());

        $this->delete("/comex/schedules/{$schedule->id}/unpaid")->assertSessionHas('error');
    }

    public function test_the_list_filters_and_audits_one_view_per_visit_and_history_is_lazy(): void
    {
        $schedule = ComexSchedule::factory()->create();
        $paid = ComexExaminee::factory()->paid()->create(['schedule_id' => $schedule->id, 'name' => 'Paid Person']);
        ComexExaminee::factory()->create(['schedule_id' => $schedule->id, 'name' => 'Pending Person']);
        $this->signIn();

        $this->get("/comex/schedules/{$schedule->id}/examinees")->assertInertia(fn ($page) => $page->has('examinees.data', 2)->missing('history'));
        $this->get("/comex/schedules/{$schedule->id}/examinees?status=pending")->assertInertia(fn ($page) => $page->has('examinees.data', 1)->where('examinees.data.0.name', 'Pending Person'));
        $this->get("/comex/schedules/{$schedule->id}/examinees?search=Paid")->assertInertia(fn ($page) => $page->has('examinees.data', 1));
        $this->assertSame(1, AuditLog::where('action', 'comex.examinees.viewed')->count());

        $this->post("/comex/examinees/{$paid->id}/receipt", ['or_no' => '77', 'or_date' => now()->toDateString()]);
        $this->get("/comex/schedules/{$schedule->id}/examinees?history={$paid->id}")
            ->assertInertia(fn ($page) => $page->reloadOnly('history', fn ($reload) => $reload->where('history.0.action', 'comex.examinee.receipt')));
    }

    public function test_the_report_totals_a_year(): void
    {
        $schedule = ComexSchedule::factory()->create(['exam_date' => '2026-03-15', 'total_slots' => 10]);
        ComexExaminee::factory()->paid()->count(2)->create(['schedule_id' => $schedule->id]);
        ComexExaminee::factory()->create(['schedule_id' => $schedule->id]);
        ComexSchedule::factory()->create(['exam_date' => '2025-03-15']);

        $this->signIn()->get('/comex/report?year=2026')
            ->assertInertia(fn ($page) => $page
                ->where('year', 2026)
                ->where('years', [2026, 2025])
                ->has('rows', 1)
                ->where('totals.paid', 2)
                ->where('totals.unpaid', 1)
                ->where('totals.total_slots', 10));
    }

    public function test_the_export_is_a_csv_of_the_date_and_is_audited(): void
    {
        $schedule = ComexSchedule::factory()->create(['exam_date' => '2026-12-06']);
        ComexExaminee::factory()->create(['schedule_id' => $schedule->id, 'name' => 'Juan Dela Cruz']);

        $response = $this->signIn()->get("/comex/schedules/{$schedule->id}/export");

        $response->assertOk()->assertDownload('COMEX examinees 2026-12-06.csv');
        $this->assertStringContainsString('Juan Dela Cruz', $response->streamedContent());
        $this->assertTrue(AuditLog::where('action', 'comex.examinees.exported')->exists());
    }
}

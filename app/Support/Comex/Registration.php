<?php

namespace App\Support\Comex;

use App\Mail\ComexConfirmation;
use App\Models\AuditLog;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What staff do to a COMEX date's examinees. A slot is held by an examinee
 * with an official receipt, so adding someone, recording a receipt and moving
 * paid examinees are checked against the slots left, with the date's row
 * locked so two staff cannot take the last slot together.
 */
class Registration
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function add(ComexSchedule $schedule, array $data, User $by): ComexExaminee
    {
        return DB::transaction(function () use ($schedule, $data, $by) {
            $this->lock($schedule);

            if ($schedule->availableSlots() <= 0) {
                throw ValidationException::withMessages(['name' => 'No available slots for the selected date.']);
            }

            $examinee = $schedule->examinees()->create([...$data, 'action_officer' => $by->username]);
            AuditLog::record('comex.examinee.added', $examinee, after: ['name' => $examinee->name, 'date' => $schedule->exam_date->toDateString()], user: $by);

            return $examinee;
        });
    }

    /**
     * Records the official receipt, which confirms the slot, and emails the
     * examinee the first time. Returns whether the email went out (null when
     * none was due).
     */
    public function recordReceipt(ComexExaminee $examinee, string $orNo, string $orDate, User $by): ?bool
    {
        $firstReceipt = DB::transaction(function () use ($examinee, $orNo, $orDate, $by) {
            $schedule = $this->lock($examinee->schedule);
            $firstReceipt = ! $examinee->isPaid();

            if ($firstReceipt && $schedule->availableSlots() <= 0) {
                throw ValidationException::withMessages(['or_no' => 'No slots are left on this date. Move the examinee to another date first.']);
            }

            $before = $examinee->only('or_no', 'or_date');
            $examinee->update(['or_no' => $orNo, 'or_date' => $orDate, 'action_officer' => $by->username]);
            AuditLog::record('comex.examinee.receipt', $examinee, before: $before, after: ['or_no' => $orNo, 'or_date' => $orDate], user: $by);

            return $firstReceipt;
        });

        return $firstReceipt ? $this->confirm($examinee) : null;
    }

    /**
     * Moves examinees to another date, which must have room for those of them
     * that are paid.
     *
     * @param  list<int>  $ids
     */
    public function move(ComexSchedule $from, array $ids, ComexSchedule $to, User $by): int
    {
        return DB::transaction(function () use ($from, $ids, $to, $by) {
            $this->lock($to);
            $examinees = $from->examinees()->whereKey($ids)->get();
            $paid = $examinees->filter->isPaid()->count();

            if ($paid > $to->availableSlots()) {
                throw ValidationException::withMessages(['to_schedule_id' => "That date has {$to->availableSlots()} slot(s) left, but {$paid} of the selected examinees have paid."]);
            }

            foreach ($examinees as $examinee) {
                $examinee->update(['schedule_id' => $to->id, 'action_officer' => $by->username]);
                AuditLog::record('comex.examinee.moved', $examinee, before: ['date' => $from->exam_date->toDateString()], after: ['date' => $to->exam_date->toDateString()], user: $by);
            }

            return $examinees->count();
        });
    }

    /**
     * Deletes the examinees of a date who have no official receipt.
     */
    public function purgeUnpaid(ComexSchedule $schedule, User $by): int
    {
        return DB::transaction(function () use ($schedule, $by) {
            $deleted = $schedule->examinees()->whereNull('or_no')->delete();

            if ($deleted > 0) {
                AuditLog::record('comex.schedule.unpaid_purged', $schedule, after: ['deleted' => $deleted], user: $by);
            }

            return $deleted;
        });
    }

    private function lock(ComexSchedule $schedule): ComexSchedule
    {
        return ComexSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
    }

    private function confirm(ComexExaminee $examinee): bool
    {
        try {
            Mail::to($examinee->email, $examinee->name)->send(new ComexConfirmation($examinee->load('schedule')));

            return true;
        } catch (Throwable $e) {
            Log::warning('COMEX confirmation email failed', ['examinee' => $examinee->id, 'message' => $e->getMessage()]);

            return false;
        }
    }
}

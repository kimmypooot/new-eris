<?php

namespace App\Support\Hge;

use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * An HGE application: the record that a graduate's Latin Honor was filed, and
 * later approved. Filing and approving are steps on one row per graduate, and
 * reverting undoes the latest step.
 *
 * Date rule: the date applied and the date approved may not fall in a year
 * BEFORE the year the graduate graduated; nobody applies for an honor before
 * earning it.
 */
class ApplicationService
{
    /**
     * The year a graduate finished: the graduation date's year, else the stored year.
     */
    public static function graduationYear(HgeGraduate $graduate): int
    {
        return $graduate->graduation_date !== null ? (int) $graduate->graduation_date->format('Y') : (int) $graduate->graduation_year;
    }

    /**
     * The applications dated (applied or approved) in a year before their graduate graduated.
     *
     * @return \Illuminate\Support\Collection<int, HgeApplication>
     */
    public static function datedBeforeGraduation(): \Illuminate\Support\Collection
    {
        return HgeApplication::query()->with('graduate')->get()->filter(function (HgeApplication $application) {
            $year = self::graduationYear($application->graduate);

            return (int) $application->application_date->format('Y') < $year
                || ($application->approved_at !== null && (int) $application->approved_at->format('Y') < $year);
        });
    }

    /**
     * Why a date is not acceptable for this graduate, or null when it is.
     */
    public static function dateError(int $graduationYear, string $date, string $label): ?string
    {
        $year = (int) substr($date, 0, 4);

        return $year >= $graduationYear
            ? null
            : "The {$label} ({$year}) is invalid: it is before the year the applicant graduated ({$graduationYear}). Enter a date in {$graduationYear} or later.";
    }

    /**
     * @return array{ok: true}|array{ok: false, error: string}
     */
    public function file(HgeGraduate $graduate, string $date, ?User $by): array
    {
        if ($error = self::dateError(self::graduationYear($graduate), $date, 'date of application')) {
            return ['ok' => false, 'error' => $error];
        }

        try {
            HgeApplication::create(['graduate_id' => $graduate->id, 'applied_by' => $by?->id, 'application_date' => $date]);
        } catch (UniqueConstraintViolationException) {
            return ['ok' => false, 'error' => 'This graduate has already filed an application.'];
        }

        return ['ok' => true];
    }

    /**
     * Approval never files on its own; it adds a date and an approver to an existing filing.
     *
     * @return array{ok: true}|array{ok: false, error: string}
     */
    public function approve(HgeGraduate $graduate, string $date, ?User $by): array
    {
        $application = $graduate->application;

        if ($application === null) {
            return ['ok' => false, 'error' => 'This graduate has not filed an application yet.'];
        }

        if ($error = self::dateError(self::graduationYear($graduate), $date, 'date of approval')) {
            return ['ok' => false, 'error' => $error];
        }

        $application->update(['approved_at' => $date, 'approved_by' => $by?->id]);

        return ['ok' => true];
    }

    /**
     * Undoes the latest step. An approval is cleared (the filing stays, back to
     * "processing" with its original date), which only an administrator may do.
     * A filing that was never approved is removed entirely, since there is no
     * "cleared but still filed" state; whoever may file may take that back.
     *
     * @return array{ok: true, reverted: 'approval'|'application'}|array{ok: false, error: string}
     */
    public function revert(HgeGraduate $graduate, bool $isAdmin): array
    {
        $application = $graduate->application;

        if ($application === null) {
            return ['ok' => false, 'error' => 'This graduate has not filed an application.'];
        }

        if ($application->isApproved()) {
            if (! $isAdmin) {
                return ['ok' => false, 'error' => 'Administrator access is required to revert an approval.'];
            }

            $application->update(['approved_at' => null, 'approved_by' => null]);

            return ['ok' => true, 'reverted' => 'approval'];
        }

        $application->delete();

        return ['ok' => true, 'reverted' => 'application'];
    }
}

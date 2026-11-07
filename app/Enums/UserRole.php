<?php

namespace App\Enums;

/**
 * A staff member's ERIS role. The values are the `application_roles.code`
 * that IMIS sends at sign-in; IMIS is the only place they are granted.
 * Placeholders until the legacy ERIS roles are mapped (docs/migration-plan.md).
 */
enum UserRole: string
{
    /** Runs ERIS: settings, and every examination record. */
    case Admin = 'admin';

    /** Works the day-to-day examination records. */
    case User = 'user';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrator',
            self::User => 'User',
        };
    }
}

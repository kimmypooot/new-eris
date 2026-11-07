<?php

namespace App\Enums;

/**
 * Where an ENLOOKUP examination schedule stands.
 */
enum ScheduleStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Cancelled = 'cancelled';
    case Completed = 'completed';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * The Badge tone the staff screens use.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Cancelled => 'danger',
            self::Inactive, self::Completed => 'neutral',
        };
    }
}

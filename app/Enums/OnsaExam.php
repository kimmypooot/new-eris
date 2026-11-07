<?php

namespace App\Enums;

/**
 * The examinations whose Notices of School Assignment ONSA holds. The values
 * are the suffixes of the legacy `db_onsa_*` tables.
 */
enum OnsaExam: string
{
    case Professional = 'prof';
    case Subprofessional = 'subprof';
    case Foe = 'foe';
    case Poe = 'poe';
    case Bclte = 'bclte';

    public function label(): string
    {
        return match ($this) {
            self::Professional => 'Career Service Examination - Paper and Pen Test (Professional)',
            self::Subprofessional => 'Career Service Examination - Paper and Pen Test (Subprofessional)',
            self::Foe => 'Fire Officer Examination (FOE)',
            self::Poe => 'Penology Officer Examination (POE)',
            self::Bclte => 'Basic Competency for Local Treasury Examination (BCLTE)',
        };
    }
}

<?php

namespace App\Enums;

/**
 * The special eligibilities whose grantees the SPELS central database holds.
 * The values are the suffixes of the legacy `db_*` tables.
 */
enum Eligibility: string
{
    case HonorGraduate = 'hge';
    case BarangayOfficial = 'boe';
    case Category1 = 'cat1';
    case Category2 = 'cat2';
    case BarangayHealthWorker = 'bhw';
    case BarangayNutritionScholar = 'bns';
    case Edp = 'edp';
    case SanggunianFirstLevel = 'sme1st';
    case SanggunianSecondLevel = 'sme2nd';
    case PreferenceRating = 'preference';

    public function label(): string
    {
        return match ($this) {
            self::HonorGraduate => 'Honor Graduate Eligibility',
            self::BarangayOfficial => 'Barangay Official Eligibility',
            self::Category1 => 'MC No 11 - Category 1',
            self::Category2 => 'MC No 11 - Category 2',
            self::BarangayHealthWorker => 'Barangay Health Worker',
            self::BarangayNutritionScholar => 'Barangay Nutrition Scholar',
            self::Edp => 'Electronic Data Processing Specialist Eligibility',
            self::SanggunianFirstLevel => 'Sanggunian Member Eligibility (1st Level)',
            self::SanggunianSecondLevel => 'Sanggunian Member Eligibility (2nd Level)',
            self::PreferenceRating => 'Preference Rating',
        };
    }
}

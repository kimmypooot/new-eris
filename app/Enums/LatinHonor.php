<?php

namespace App\Enums;

/**
 * The Latin Honor a graduate holds, lowest to highest.
 */
enum LatinHonor: string
{
    case CumLaude = 'CUM LAUDE';
    case MagnaCumLaude = 'MAGNA CUM LAUDE';
    case SummaCumLaude = 'SUMMA CUM LAUDE';

    public function label(): string
    {
        return ucwords(strtolower($this->value));
    }
}

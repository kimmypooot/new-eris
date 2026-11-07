<?php

namespace App\Enums;

/**
 * The kind of Career Service Examination a COMEX date is for.
 */
enum ComexExamType: string
{
    case Professional = 'professional';
    case Subprofessional = 'subprofessional';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}

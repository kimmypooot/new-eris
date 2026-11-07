<?php

namespace App\Enums;

/**
 * How a graduate row got into the database. A row a person edits becomes `Manual`.
 */
enum GraduateSource: string
{
    case Ai = 'ai';
    case Ocr = 'ocr';
    case Text = 'text';
    case Manual = 'manual';
    case Template = 'template';

    public function label(): string
    {
        return strtoupper($this->value);
    }
}

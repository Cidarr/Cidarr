<?php

namespace App\Enums;

enum SubtitleMode: string
{
    case Embedded = 'embedded';
    case External = 'external';
    case Remove = 'remove';

    public function label(): string
    {
        return match ($this) {
            self::Embedded => 'Keep embedded',
            self::External => 'Save as separate files',
            self::Remove => 'Remove all',
        };
    }
}

<?php

namespace App\Enums;

enum AudioLanguageMode: string
{
    case All = 'all';
    case Keep = 'keep';
    case Skip = 'skip';

    public function label(): string
    {
        return match ($this) {
            self::All => 'Keep all',
            self::Keep => 'Keep only',
            self::Skip => 'Remove selected',
        };
    }
}

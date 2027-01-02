<?php

namespace App\Enums;

enum MediaFileStatus: string
{
    case Pending = 'pending';
    case MatchesProfile = 'matches_profile';
    case NeedsWork = 'needs_work';
    case Missing = 'missing';
    case Error = 'error';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::MatchesProfile => 'Matches Profile',
            self::NeedsWork => 'Needs Work',
            self::Missing => 'Missing',
            self::Error => 'Error',
        };
    }
}

<?php

namespace App\Enums;

enum MediaFileStatus: string
{
    case Pending = 'pending';
    case DirectPlay = 'direct_play';
    case NeedsWork = 'needs_work';
    case Missing = 'missing';
    case Error = 'error';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::DirectPlay => 'Direct play',
            self::NeedsWork => 'Needs work',
            self::Missing => 'Missing',
            self::Error => 'Error',
        };
    }
}

<?php

namespace App\Enums;

enum AudioMode: string
{
    case Universal = 'universal';
    case StereoOnly = 'stereo_only';
    case Copy = 'copy';

    public function label(): string
    {
        return match ($this) {
            self::Universal => 'Universal (AAC stereo + surround)',
            self::StereoOnly => 'Stereo only',
            self::Copy => 'Leave untouched (copy)',
        };
    }
}

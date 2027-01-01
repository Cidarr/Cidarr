<?php

namespace App\Enums;

enum HardwareAcceleration: string
{
    case Vaapi = 'vaapi';
    case Qsv = 'qsv';
    case Nvenc = 'nvenc';

    public function label(): string
    {
        return match ($this) {
            self::Vaapi => 'VAAPI',
            self::Qsv => 'Quick Sync',
            self::Nvenc => 'NVENC',
        };
    }
}

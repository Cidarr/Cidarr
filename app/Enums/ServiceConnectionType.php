<?php

namespace App\Enums;

enum ServiceConnectionType: string
{
    case S3 = 's3';

    public function label(): string
    {
        return match ($this) {
            self::S3 => 'S3 Storage',
        };
    }
}

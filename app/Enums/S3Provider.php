<?php

namespace App\Enums;

enum S3Provider: string
{
    case CloudflareR2 = 'r2';
    case Hetzner = 'hetzner';
    case Aws = 'aws';
    case Other = 'other';

    public function needsEndpoint(): bool
    {
        return in_array($this, [self::CloudflareR2, self::Other], true);
    }
}

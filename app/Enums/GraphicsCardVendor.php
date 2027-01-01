<?php

namespace App\Enums;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

enum GraphicsCardVendor: string
{
    case Amd = '0x1002';
    case Intel = '0x8086';
    case Nvidia = '0x10de';

    public static function ofRenderDevice(string $device): ?self
    {
        $path = config()->string('cidarr.graphics_cards').'/'.File::basename($device).'/device/vendor';

        return File::isFile($path) ? self::tryFrom(Str::trim(File::get($path))) : null;
    }
}

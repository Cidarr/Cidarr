<?php

namespace App\Enums;

/**
 * What converts HDR to SDR on the card. Jellyfin uses the same one for each brand.
 */
enum HardwareFilters
{
    case Vulkan;
    case OpenCl;
    case Cuda;

    public static function for(HardwareAcceleration $acceleration, string $device): self
    {
        return match ($acceleration) {
            HardwareAcceleration::Nvenc => self::Cuda,
            HardwareAcceleration::Qsv => self::OpenCl,
            HardwareAcceleration::Vaapi => GraphicsCardVendor::ofRenderDevice($device) === GraphicsCardVendor::Intel ? self::OpenCl : self::Vulkan,
        };
    }
}

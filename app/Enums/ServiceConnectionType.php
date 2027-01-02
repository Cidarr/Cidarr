<?php

namespace App\Enums;

enum ServiceConnectionType: string
{
    case S3 = 's3';
    case Jellyfin = 'jellyfin';
    case Emby = 'emby';
    case Plex = 'plex';

    /**
     * @return array<int, self>
     */
    public static function mediaServers(): array
    {
        return [self::Jellyfin, self::Emby, self::Plex];
    }

    public function isMediaServer(): bool
    {
        return in_array($this, self::mediaServers(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::S3 => 'S3 Storage',
            self::Jellyfin => 'Jellyfin',
            self::Emby => 'Emby',
            self::Plex => 'Plex',
        };
    }
}

<?php

namespace App\Enums;

enum VideoCodec: string
{
    case H264 = 'h264';
    case H264OrHevc = 'h264_hevc';
    case Hevc = 'hevc';
    case H264OrHevcOrAv1 = 'h264_hevc_av1';
    case Av1 = 'av1';

    public function keeps(string $codec): bool
    {
        return in_array($codec, match ($this) {
            self::H264 => ['h264'],
            self::H264OrHevc => ['h264', 'hevc'],
            self::Hevc => ['hevc'],
            self::H264OrHevcOrAv1 => ['h264', 'hevc', 'av1'],
            self::Av1 => ['av1'],
        }, true);
    }

    public function allowsHdr(): bool
    {
        return $this !== self::H264;
    }

    public function targetCodec(): string
    {
        return match ($this) {
            self::H264 => 'h264',
            self::H264OrHevc, self::Hevc => 'hevc',
            self::H264OrHevcOrAv1, self::Av1 => 'av1',
        };
    }
}

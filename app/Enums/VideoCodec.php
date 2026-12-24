<?php

namespace App\Enums;

enum VideoCodec: string
{
    case H264 = 'h264';
    case H264OrHevc = 'h264_hevc';
    case Hevc = 'hevc';

    public function allowsHevc(): bool
    {
        return $this !== self::H264;
    }

    public function allowsH264(): bool
    {
        return $this !== self::Hevc;
    }

    public function targetCodec(): string
    {
        return $this === self::H264 ? 'h264' : 'hevc';
    }

    public function encoder(): string
    {
        return $this === self::H264 ? 'libx264' : 'libx265';
    }
}

<?php

namespace App\Enums;

enum ContainerFormat: string
{
    case Mp4 = 'mp4';
    case Mkv = 'mkv';

    public function label(): string
    {
        return match ($this) {
            self::Mp4 => 'MP4',
            self::Mkv => 'MKV',
        };
    }

    public function extension(): string
    {
        return $this->value;
    }

    public function ffmpegFormat(): string
    {
        return match ($this) {
            self::Mp4 => 'mp4',
            self::Mkv => 'matroska',
        };
    }
}

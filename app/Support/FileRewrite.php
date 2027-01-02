<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

final class FileRewrite
{
    /**
     * With +faststart, ffmpeg writes the whole MP4 a second time without reporting progress.
     * It then reads the file it is writing, so Linux shows a read-only handle with its position in /proc.
     */
    public static function share(int $processId, string $path): ?float
    {
        clearstatcache(true, $path);

        if (! File::isFile($path) || File::size($path) === 0) {
            return null;
        }

        $file = realpath($path);

        $position = collect(File::glob("/proc/{$processId}/fd/*"))
            ->filter(fn (string $handle): bool => @readlink($handle) === $file) // the handle can be closed in the meantime
            ->map(fn (string $handle): string => (string) @file_get_contents("/proc/{$processId}/fdinfo/".File::basename($handle))) // files in /proc report a size of 0, and this one can be gone as well
            ->filter(fn (string $info): bool => (octdec(Str::match('/^flags:\s+(\d+)/m', $info)) & 3) === 0) // the last two bits hold the access mode, and 0 is read-only
            ->map(fn (string $info): int => (int) Str::match('/^pos:\s+(\d+)/m', $info))
            ->max();

        return $position === null ? null : min(1.0, $position / File::size($path));
    }
}

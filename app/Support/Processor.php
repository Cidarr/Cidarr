<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

final class Processor
{
    public static function threads(): int
    {
        return max(1, self::available()->count());
    }

    /**
     * @return array<int, string>
     */
    public static function backgroundCommand(?int $maxThreads): array
    {
        return [
            'nice', '-n', '10', // gives way to other processes in the same container; Docker divides the processor between containers by their CPU shares
            'ionice', '-c', '3', // only reads and writes when nothing else needs the disk, if the disk uses the BFQ or mq-deadline scheduler
            ...($maxThreads === null ? [] : ['taskset', '-c', self::available()->take($maxThreads)->implode(',')]), // every process started from here stays on these threads, and ffmpeg, x264 and x265 start fewer threads
        ];
    }

    /**
     * @return Collection<int, int>
     */
    private static function available(): Collection
    {
        return Str::of(File::get('/proc/self/status')) // the kernel lists the threads this process may use as "Cpus_allowed_list: 0-3,8", which also follows a Docker cpuset
            ->match('/^Cpus_allowed_list:\s*(\S+)$/m')
            ->explode(',')
            ->flatMap(fn (string $range): array => range((int) Str::before($range, '-'), (int) Str::after($range, '-')));
    }
}

<?php

namespace App\Support;

use Illuminate\Support\Str;

final class CommandLine
{
    /**
     * @param  iterable<int, string>  $arguments
     */
    public static function format(iterable $arguments): string
    {
        return collect($arguments)
            ->map(fn (string $argument): string => Str::isMatch('/[\s"\'\\\\]/', $argument) ? escapeshellarg($argument) : $argument)
            ->join(' ');
    }
}

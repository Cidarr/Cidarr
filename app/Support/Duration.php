<?php

namespace App\Support;

use Carbon\CarbonInterval;

final class Duration
{
    public static function short(float $seconds): string
    {
        return CarbonInterval::seconds((int) round($seconds))->cascade()->forHumans(short: true);
    }

    public static function clock(float $seconds): string
    {
        return CarbonInterval::seconds((int) $seconds)->cascade()->format('%H:%I:%S');
    }
}

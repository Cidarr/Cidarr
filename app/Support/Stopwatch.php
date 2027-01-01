<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final readonly class Stopwatch
{
    private CarbonImmutable $startedAt;

    private float $pausedBefore;

    public function __construct(private ?ConversionControl $control = null)
    {
        $this->startedAt = CarbonImmutable::now();
        $this->pausedBefore = $control?->pausedSeconds() ?? 0.0;
    }

    public function activeSeconds(): float
    {
        $pausedSeconds = ($this->control?->pausedSeconds() ?? 0.0) - $this->pausedBefore;

        return max(0.0, $this->startedAt->diffInSeconds(CarbonImmutable::now()) - $pausedSeconds);
    }
}

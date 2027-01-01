<?php

namespace App\Support;

use App\Enums\ConversionStatus;
use Illuminate\Support\Str;

final class PhaseTimer
{
    private ?ConversionStatus $phase = null;

    private ?Stopwatch $stopwatch = null;

    /** @var array<string, float> */
    private array $seconds = [];

    public function __construct(private readonly ConversionControl $control) {}

    public function start(ConversionStatus $phase): void
    {
        $this->stop();
        $this->phase = $phase;
        $this->stopwatch = new Stopwatch($this->control);
    }

    public function stop(): void
    {
        if ($this->phase === null || $this->stopwatch === null) {
            return;
        }

        $label = Str::lower($this->phase->label());
        $this->seconds[$label] = ($this->seconds[$label] ?? 0.0) + $this->stopwatch->activeSeconds();
        $this->phase = null;
    }

    public function summary(): string
    {
        return collect($this->seconds)
            ->map(fn (float $seconds, string $label): string => "{$label} ".Duration::short($seconds))
            ->join(', ');
    }
}

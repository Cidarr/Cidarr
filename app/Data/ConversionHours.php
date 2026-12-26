<?php

namespace App\Data;

use Carbon\CarbonImmutable;

final readonly class ConversionHours
{
    public const string DEFAULT_START = '01:00';

    public const string DEFAULT_END = '08:00';

    public function __construct(
        public string $start = self::DEFAULT_START,
        public string $end = self::DEFAULT_END,
    ) {}

    public function startsAt(CarbonImmutable $day): CarbonImmutable
    {
        return $day->setTimeFromTimeString($this->start);
    }

    public function endsAt(CarbonImmutable $day): CarbonImmutable
    {
        $endDay = $this->end <= $this->start ? $day->addDay() : $day;

        return $endDay->setTimeFromTimeString($this->end);
    }

    public function contain(CarbonImmutable $moment, CarbonImmutable $day): bool
    {
        return $moment->gte($this->startsAt($day)) && $moment->lt($this->endsAt($day));
    }

    public function areSkippedOn(CarbonImmutable $day): bool
    {
        return $this->startsAt($day)->gte($this->endsAt($day));
    }

    /**
     * @return array{start: string, end: string}
     */
    public function toArray(): array
    {
        return ['start' => $this->start, 'end' => $this->end];
    }
}

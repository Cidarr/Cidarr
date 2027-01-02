<?php

namespace App\Data;

final readonly class Scene
{
    public function __construct(
        public int $number,
        public float $start,
        public ?float $end,
        public int $frameCount,
        public float $duration,
    ) {}

    public static function startingFrame(int $frame, int $framesPerOutputFrame): int
    {
        return $frame - $frame % $framesPerOutputFrame;
    }

    /**
     * @param  array<int, float>  $times
     */
    public static function between(int $number, int $start, int $end, array $times, float $sourceRate, int $framesPerOutputFrame): self
    {
        $isLast = ! isset($times[$end]);
        $endTime = $isLast ? array_last($times) + 1 / $sourceRate : $times[$end];

        return new self(
            number: $number,
            start: $start === 0 ? 0.0 : ($times[$start - 1] + $times[$start]) / 2,
            end: $isLast ? null : ($times[$end - 1] + $endTime) / 2,
            frameCount: (int) ceil(($end - $start) / $framesPerOutputFrame),
            duration: $endTime - $times[$start],
        );
    }

    public function position(): int
    {
        return $this->number + 1;
    }

    /**
     * @return array{number: int, start: float, end: float|null, frameCount: int, duration: float}
     */
    public function toArray(): array
    {
        return [
            'number' => $this->number,
            'start' => $this->start,
            'end' => $this->end,
            'frameCount' => $this->frameCount,
            'duration' => $this->duration,
        ];
    }

    /**
     * @param  array{number: int, start: float|int, end: float|int|null, frameCount: int, duration: float|int}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            number: $data['number'],
            start: (float) $data['start'],
            end: $data['end'] === null ? null : (float) $data['end'],
            frameCount: $data['frameCount'],
            duration: (float) $data['duration'],
        );
    }
}

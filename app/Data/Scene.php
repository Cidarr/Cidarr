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

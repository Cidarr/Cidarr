<?php

namespace App\Data;

use Illuminate\Support\Collection;

final readonly class FfmpegCommand
{
    /**
     * @param  Collection<int, string>  $arguments
     * @param  Collection<int, string>  $steps
     * @param  Collection<int, PlannedTrack>  $tracks
     * @param  Collection<int, PlannedExternalSubtitle>  $externalSubtitles
     */
    public function __construct(
        public Collection $arguments,
        public Collection $steps,
        public Collection $tracks,
        public string $output,
        public ?Ratio $frameRate,
        public Collection $externalSubtitles = new Collection,
        public ?string $input = null,
    ) {}

    /**
     * @param  'v'|'a'|'s'  $type
     */
    public function trackCount(string $type): int
    {
        return $this->tracks->filter(fn (PlannedTrack $track): bool => $track->type === $type)->count();
    }

    /**
     * @return array<int, bool>
     */
    public function subtitleEnabledFlags(): array
    {
        return $this->tracks
            ->filter(fn (PlannedTrack $track): bool => $track->type === 's')
            ->values()
            ->map(fn (PlannedTrack $track): bool => $track->enabled)
            ->all();
    }
}

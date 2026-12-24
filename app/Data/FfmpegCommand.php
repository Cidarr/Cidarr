<?php

namespace App\Data;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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

    public function optionValue(string $option): ?string
    {
        $position = $this->arguments->search($option, true);

        if ($position === false) {
            return null;
        }

        $value = $this->arguments->get($position + 1);

        return is_string($value) ? $value : null;
    }

    public function reencodesVideo(): bool
    {
        return $this->optionValue('-crf:v:0') !== null;
    }

    public function withCrf(int $crf, ?string $qualityLabel = null): self
    {
        $position = $this->arguments->search('-crf:v:0', true);

        if ($position === false) {
            return $this;
        }

        $arguments = $this->arguments->values()->all();
        $arguments[$position + 1] = (string) $crf;

        $steps = $qualityLabel !== null
            ? $this->steps->map(fn (string $step): string => Str::replaceMatches('/smart quality \d+\/100/', $qualityLabel, $step))
            : $this->steps;

        return new self(
            arguments: collect($arguments),
            steps: $steps,
            tracks: $this->tracks,
            output: $this->output,
            frameRate: $this->frameRate,
            externalSubtitles: $this->externalSubtitles,
            input: $this->input,
        );
    }
}

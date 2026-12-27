<?php

namespace App\Data;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class FfmpegCommand
{
    private const array TRACK_OPTIONS = ['-tag:', '-metadata:', '-disposition:'];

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
        return $this->optionValue('-crf:v:0') !== null || $this->isTwoPass();
    }

    public function isTwoPass(): bool
    {
        return $this->optionValue('-pass:v:0') !== null;
    }

    public function firstPass(): self
    {
        return new self(
            arguments: $this->arguments
                ->takeUntil('-map')
                ->concat(['-map', (string) $this->optionValue('-map')])
                ->concat($this->videoOptions()
                    ->reject(fn (array $option): bool => Str::startsWith($option[0], self::TRACK_OPTIONS))
                    ->map(fn (array $option): array => $option[0] === '-pass:v:0' ? [$option[0], '1'] : $option)
                    ->flatten())
                ->concat(['-f', 'null', '-'])
                ->values(),
            steps: $this->steps,
            tracks: $this->tracks,
            output: $this->output,
            frameRate: $this->frameRate,
            input: $this->input,
        );
    }

    /**
     * @return Collection<int, string>
     */
    public function videoEncoderOptions(): Collection
    {
        return $this->videoOptions()
            ->reject(fn (array $option): bool => Str::startsWith($option[0], ['-filter:', '-crf:', ...self::TRACK_OPTIONS]))
            ->flatten()
            ->values();
    }

    public function withJoinedScenes(string $listPath, float $videoStart, VideoStream $source, string $qualityLabel): self
    {
        $replaced = $this->videoOptions()->reject(fn (array $option): bool => Str::startsWith($option[0], self::TRACK_OPTIONS));
        $arguments = $this->arguments->values()->forget($replaced->keys()->flatMap(fn (int $position): array => [$position, $position + 1])->all());
        $inputPosition = (int) $this->arguments->search('-i', true);
        $mapPosition = (int) $this->arguments->search('-map', true);

        return new self(
            arguments: $arguments->flatMap(fn (string $argument, int $position): array => match ($position) {
                // the joined scenes start at 0, and -itsoffset puts them back at the moment the video starts in the original
                $inputPosition + 1 => [$argument, '-itsoffset', (string) round($videoStart, 6), '-f', 'concat', '-safe', '0', '-i', $listPath],
                $mapPosition + 1 => [
                    '1:v:0',
                    '-c:v:0', 'copy',
                    ...($source->language !== null ? ['-metadata:s:v:0', "language={$source->language}"] : []),
                    ...($source->title !== null ? ['-metadata:s:v:0', "title={$source->title}"] : []),
                ],
                default => [$argument],
            })->values(),
            steps: $this->withQualityLabel($qualityLabel),
            tracks: $this->tracks,
            output: $this->output,
            frameRate: $this->frameRate,
            externalSubtitles: $this->externalSubtitles,
            input: $this->input,
        );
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
            ? $this->withQualityLabel($qualityLabel)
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

    /**
     * @return Collection<int, string>
     */
    private function withQualityLabel(string $label): Collection
    {
        return $this->steps->map(fn (string $step): string => Str::replaceMatches('/smart quality \d+\/100( per scene)?/', $label, $step));
    }

    /**
     * @return Collection<int, array{string, string}>
     */
    private function videoOptions(): Collection
    {
        $arguments = $this->arguments->values();

        return $arguments
            ->filter(fn (string $argument): bool => Str::startsWith($argument, '-') && Str::endsWith($argument, ':v:0'))
            ->map(fn (string $option, int $position): array => [$option, (string) $arguments->get($position + 1)]);
    }
}

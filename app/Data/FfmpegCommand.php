<?php

namespace App\Data;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class FfmpegCommand
{
    private const array TRACK_OPTIONS = ['-tag:', '-metadata:', '-disposition:'];

    private const array QUALITY_OPTIONS = ['-crf:v:0', '-qp:v:0', '-global_quality:v:0', '-cq:v:0'];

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
        public ?HardwareEncoder $hardware = null,
        public ?self $fallback = null,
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
        return ! in_array($this->optionValue('-c:v:0'), [null, 'copy'], true);
    }

    public function movesIndexToFront(): bool
    {
        return Str::contains((string) $this->optionValue('-movflags'), 'faststart');
    }

    public function isTwoPass(): bool
    {
        return $this->optionValue('-pass:v:0') !== null;
    }

    public function qualityOption(): ?string
    {
        return collect(self::QUALITY_OPTIONS)->first(fn (string $option): bool => $this->arguments->contains($option));
    }

    public function qualityValue(float $crf): string
    {
        return (string) ($this->encodesAv1() && $this->qualityOption() === '-qp:v:0' ? HardwareEncoder::av1Qp($crf) : $crf);
    }

    public function encodesTenBit(): bool
    {
        return $this->optionValue('-profile:v:0') === 'main10' || $this->encodesAv1();
    }

    public function encodesAv1(): bool
    {
        return Str::contains((string) $this->optionValue('-c:v:0'), 'av1');
    }

    public function pictureFilter(): ?string
    {
        $filter = $this->optionValue('-filter:v:0') ?? $this->tracks->first(fn (PlannedTrack $track): bool => $track->filterComplex !== null)?->filterBeforeOverlay;

        return $filter === null || $this->hardware === null || $this->hardware->filters !== null
            ? $filter
            : Str::chopEnd($filter, ','.$this->hardware->uploadFilter($this->encodesTenBit()));
    }

    public function referenceFilter(): ?string
    {
        return $this->hardware?->filters === null
            ? $this->pictureFilter()
            : "{$this->pictureFilter()},{$this->hardware->downloadFilter($this->encodesTenBit())}";
    }

    public function withStep(string $step): self
    {
        return clone($this, ['steps' => $this->steps->concat([$step])]);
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
            ->reject(fn (array $option): bool => Str::startsWith($option[0], ['-filter:', ...self::QUALITY_OPTIONS, ...self::TRACK_OPTIONS]))
            ->flatten()
            ->values();
    }

    public function withJoinedScenes(string $listPath, float $videoStart, VideoStream $source, string $qualityLabel): self
    {
        $replaced = $this->videoOptions()->reject(fn (array $option): bool => Str::startsWith($option[0], self::TRACK_OPTIONS));
        $arguments = $this->arguments->values()->forget($replaced->keys()->flatMap(fn (int $position): array => [$position, $position + 1])->all());
        $inputPosition = (int) $this->arguments->search('-i', true);
        $mapPosition = (int) $this->arguments->search('-map', true);

        if ($this->hardware !== null) {
            $arguments->forget(range($inputPosition - count($this->hardware->inputArguments()), $inputPosition - 1));
        }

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
        $position = $this->arguments->search(fn (string $argument): bool => $argument === $this->qualityOption());

        if ($position === false) {
            return $this;
        }

        $arguments = $this->arguments->values()->all();
        $arguments[$position + 1] = $this->qualityValue($crf);

        return clone($this, [
            'arguments' => collect($arguments),
            'steps' => $qualityLabel !== null ? $this->withQualityLabel($qualityLabel) : $this->steps,
        ]);
    }

    /**
     * @return Collection<int, string>
     */
    private function withQualityLabel(string $label): Collection
    {
        return $this->steps->map(fn (string $step): string => Str::of($step)->replaceMatches('/smart quality \d+\/100( per scene)?/', $label)->toString());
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

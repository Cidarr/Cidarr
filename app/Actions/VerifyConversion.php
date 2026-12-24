<?php

namespace App\Actions;

use App\Data\CompatibilityProblem;
use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

final readonly class VerifyConversion
{
    private const float DURATION_TOLERANCE_SECONDS = 1.0;

    public function __construct(private CheckPlaybackCompatibility $checkPlaybackCompatibility) {}

    /**
     * @return Collection<int, string>
     */
    public function handle(MediaInfo $source, MediaInfo $converted, FfmpegCommand $command, PlaybackProfile $profile): Collection
    {
        return $this->checkPlaybackCompatibility->handle($converted, $profile)->problems
            ->map(fn (CompatibilityProblem $problem): string => "Still needs work: {$problem->reason}")
            ->concat($this->durationProblem($source, $converted))
            ->concat($this->trackCountProblems($converted, $command))
            ->concat($this->chapterProblem($source, $converted))
            ->values();
    }

    /**
     * @return array<int, string>
     */
    private function durationProblem(MediaInfo $source, MediaInfo $converted): array
    {
        if ($source->duration === null) {
            return [];
        }

        if ($converted->duration === null) {
            return ['The converted file has no duration.'];
        }

        if (abs($source->duration - $converted->duration) <= self::DURATION_TOLERANCE_SECONDS) {
            return [];
        }

        return ['The converted file is '.Number::format($converted->duration, maxPrecision: 1).' s long instead of '.Number::format($source->duration, maxPrecision: 1).' s.'];
    }

    /**
     * @return Collection<int, non-falsy-string>
     */
    private function trackCountProblems(MediaInfo $converted, FfmpegCommand $command): Collection
    {
        return collect([
            'video' => ['expected' => $command->trackCount('v'), 'found' => $converted->videoStreams->count()],
            'audio' => ['expected' => $command->trackCount('a'), 'found' => $converted->audioStreams->count()],
            'subtitle' => ['expected' => $command->trackCount('s'), 'found' => $converted->subtitleStreams->count()],
        ])
            ->reject(fn (array $count): bool => $count['expected'] === $count['found'])
            ->map(fn (array $count, string $type): string => "Expected {$count['expected']} {$type} tracks, found {$count['found']}.")
            ->values();
    }

    /**
     * @return array<int, string>
     */
    private function chapterProblem(MediaInfo $source, MediaInfo $converted): array
    {
        if ($source->chapterCount === 0 || $converted->chapterCount === $source->chapterCount) {
            return [];
        }

        return ["Expected {$source->chapterCount} chapters, found {$converted->chapterCount}."];
    }
}

<?php

namespace App\Data;

use App\Enums\ProblemArea;
use Illuminate\Support\Collection;

final readonly class CompatibilityReport
{
    /**
     * @param  Collection<int, CompatibilityProblem>  $problems
     * @param  Collection<string, AudioStream>  $mainAudioTracks
     * @param  Collection<int, non-falsy-string>  $notes
     * @param  Collection<int, CompatibilityCheck>  $checks
     */
    public function __construct(
        public PlaybackProfile $profile,
        public Collection $problems,
        public Collection $mainAudioTracks,
        public Collection $notes,
        public Collection $checks,
    ) {}

    public function playsEverywhere(): bool
    {
        return $this->problems->isEmpty();
    }

    /**
     * @return Collection<int, string>
     */
    public function reasonsFor(ProblemArea $area): Collection
    {
        return $this->problems
            ->filter(fn (CompatibilityProblem $problem): bool => $problem->area === $area)
            ->pluck('reason')
            ->values();
    }

    public function videoOnlyFails(string $label): bool
    {
        $failed = $this->checks
            ->filter(fn (CompatibilityCheck $check): bool => $check->area === ProblemArea::Video && ! $check->passed);

        return $failed->count() === 1 && $failed->first()?->label === $label;
    }

    /**
     * @return array<int, array{area: string, label: string, passed: bool, detail: string}>
     */
    public function checksAsArray(): array
    {
        return $this->checks
            ->map(fn (CompatibilityCheck $check): array => $check->toArray())
            ->values()
            ->all();
    }
}

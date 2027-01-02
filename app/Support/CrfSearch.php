<?php

namespace App\Support;

use Illuminate\Support\Collection;

final class CrfSearch
{
    public const float MIN_CRF = 5.0;

    public const float MAX_CRF = 35.0;

    public const float MAX_AV1_CRF = 55.0;

    private const int MAX_TESTS = 4;

    private const float TOLERANCE = 1.0;

    /** @var Collection<int, array{crf: float, score: float}> */
    private Collection $tests;

    public function __construct(private readonly float $target, private readonly float $step = 0.25, private readonly float $maxCrf = self::MAX_CRF)
    {
        $this->tests = collect();
    }

    public static function firstGuess(float $maxCrf): float
    {
        return (self::MIN_CRF + $maxCrf) / 2;
    }

    public function record(float $crf, float $score): void
    {
        $this->tests->push(['crf' => $crf, 'score' => $score]);
    }

    /**
     * @return Collection<int, array{crf: float, score: float}>
     */
    public function tests(): Collection
    {
        return $this->tests;
    }

    public function next(): ?float
    {
        if ($this->tests->count() >= self::MAX_TESTS || $this->testsInRange()->isNotEmpty()) {
            return null;
        }

        $low = $this->tests->where('score', '>', $this->target)->sortBy('score')->first()['crf'] ?? self::MIN_CRF;
        $high = $this->tests->where('score', '<', $this->target)->sortByDesc('score')->first()['crf'] ?? $this->maxCrf;

        if ($low > $high) {
            [$low, $high] = [self::MIN_CRF, $this->maxCrf];
        }

        $middle = ($low + $high) / 2;
        $predicted = round(($this->predict() ?? $middle) / $this->step) * $this->step;

        if ($predicted > $low && $predicted < $high && ! $this->isTested($predicted)) {
            return $predicted;
        }

        return collect(range($low, $high, $this->step))
            ->reject(fn (float $crf): bool => $this->isTested($crf))
            ->sortBy(fn (float $crf): array => [$crf === $low || $crf === $high, abs($crf - $middle)])
            ->first();
    }

    /**
     * @return array{crf: float, score: float}|null
     */
    public function best(): ?array
    {
        return $this->testsInRange()->sortByDesc('crf')->first()
            ?? $this->tests->sortBy(fn (array $test): array => [abs($test['score'] - $this->target), -$test['crf']])->first();
    }

    /**
     * @return Collection<int, array{crf: float, score: float}>
     */
    private function testsInRange(): Collection
    {
        return $this->tests->whereBetween('score', [$this->target - self::TOLERANCE, $this->target + self::TOLERANCE]);
    }

    private function isTested(float $crf): bool
    {
        return $this->tests->contains(fn (array $test): bool => $test['crf'] === $crf);
    }

    private function predict(): ?float
    {
        $points = $this->tests->sortBy('score')->values();
        $scores = $points->pluck('score');

        if ($points->count() < 2 || $scores->duplicates()->isNotEmpty() || $this->target < $scores->first() || $this->target > $scores->last()) {
            return null;
        }

        return $this->monotoneCurve($scores->all(), $points->pluck('crf')->all());
    }

    /**
     * Fritsch-Carlson interpolation, which is a straight line when there are two points.
     *
     * @param  array<int, float>  $scores
     * @param  array<int, float>  $crfs
     */
    private function monotoneCurve(array $scores, array $crfs): float
    {
        $last = count($scores) - 1;
        $slopes = [];

        for ($i = 0; $i < $last; $i++) {
            $slopes[$i] = ($crfs[$i + 1] - $crfs[$i]) / ($scores[$i + 1] - $scores[$i]);
        }

        $tangents = [$slopes[0]];

        for ($i = 1; $i < $last; $i++) {
            $tangents[$i] = $slopes[$i - 1] * $slopes[$i] <= 0 ? 0.0 : ($slopes[$i - 1] + $slopes[$i]) / 2;
        }

        $tangents[$last] = $slopes[$last - 1];

        for ($i = 0; $i < $last; $i++) {
            if ($slopes[$i] === 0.0) {
                $tangents[$i] = $tangents[$i + 1] = 0.0;

                continue;
            }

            $steepness = hypot($tangents[$i] / $slopes[$i], $tangents[$i + 1] / $slopes[$i]);

            if ($steepness > 3) {
                $tangents[$i] *= 3 / $steepness;
                $tangents[$i + 1] *= 3 / $steepness;
            }
        }

        $i = 0;

        while ($i < $last - 1 && $this->target > $scores[$i + 1]) {
            $i++;
        }

        $width = $scores[$i + 1] - $scores[$i];
        $t = ($this->target - $scores[$i]) / $width;

        return (2 * $t ** 3 - 3 * $t ** 2 + 1) * $crfs[$i]
            + ($t ** 3 - 2 * $t ** 2 + $t) * $width * $tangents[$i]
            + (-2 * $t ** 3 + 3 * $t ** 2) * $crfs[$i + 1]
            + ($t ** 3 - $t ** 2) * $width * $tangents[$i + 1];
    }
}

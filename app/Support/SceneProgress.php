<?php

namespace App\Support;

use App\Data\ConversionProgress;
use App\Data\Scene;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class SceneProgress
{
    private const float USUAL_WORK_PER_FRAME = 6.0;

    private const float MOST_BEFORE_FINISHED = 0.95;

    private const float SECONDS_BEFORE_SPEED = 30.0;

    private readonly int $totalFrames;

    private readonly int $resumedFrames;

    private int $finishedFrames;

    private int $finishedScenes;

    private int $framesHere = 0;

    private int $workHere = 0;

    private float $furthest = 0.0;

    /** @var array<int, array{work: int, frames: int}> */
    private array $running = [];

    /**
     * @param  Collection<int, Scene>  $scenes
     * @param  Collection<int, int>  $finishedNumbers
     */
    public function __construct(private readonly Collection $scenes, Collection $finishedNumbers)
    {
        $this->totalFrames = max(1, $scenes->sum('frameCount'));
        $this->resumedFrames = $scenes->whereIn('number', $finishedNumbers)->sum('frameCount');
        $this->finishedFrames = $this->resumedFrames;
        $this->finishedScenes = $finishedNumbers->count();
    }

    public function record(int $number, string $output): void
    {
        $frames = Str::matchAll('/^frame=\s*(\d+)/m', $output)->last();

        if ($frames !== null) {
            $this->running[$number] = ['work' => $this->running[$number]['work'] ?? 0, 'frames' => (int) $frames];
        }
    }

    public function finishStep(Scene $scene): void
    {
        $this->running[$scene->number] = ['work' => ($this->running[$scene->number]['work'] ?? 0) + $scene->frameCount, 'frames' => 0];
    }

    public function restartScene(int $number): void
    {
        $this->running[$number] = ['work' => 0, 'frames' => 0];
    }

    public function finishScene(Scene $scene): void
    {
        $this->workHere += $this->running[$scene->number]['work'] ?? 0;
        $this->framesHere += $scene->frameCount;
        $this->finishedScenes++;
        $this->finishedFrames += $scene->frameCount;
        unset($this->running[$scene->number]);
    }

    public function scenesDone(): int
    {
        return $this->finishedScenes;
    }

    public function sceneCount(): int
    {
        return $this->scenes->count();
    }

    public function progress(float $duration, float $activeSeconds): ConversionProgress
    {
        $workPerFrame = $this->framesHere > 0 ? $this->workHere / $this->framesHere : self::USUAL_WORK_PER_FRAME;

        $framesInProgress = $this->scenes
            ->whereIn('number', collect($this->running)->keys())
            ->sum(function (Scene $scene) use ($workPerFrame): float {
                ['work' => $work, 'frames' => $frames] = $this->running[$scene->number];

                return min($scene->frameCount * self::MOST_BEFORE_FINISHED, ($work + $frames) / $workPerFrame);
            });

        $this->furthest = max($this->furthest, ($this->finishedFrames + $framesInProgress) / $this->totalFrames);
        $doneHere = $this->furthest - $this->resumedFrames / $this->totalFrames;

        return new ConversionProgress(
            seconds: $this->furthest * $duration,
            speed: $activeSeconds < self::SECONDS_BEFORE_SPEED ? null : $doneHere * $duration / $activeSeconds,
        );
    }
}

<?php

namespace App\Support;

use App\Data\Scene;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use SplFileObject;

final class SceneStream
{
    private readonly SplFileObject $timesFile;

    private string $unreadStarts = '';

    private string $unreadTimes = '';

    /** @var array<int, int> */
    private array $starts = [0];

    /** @var array<int, float> */
    private array $times = [];

    private int $reported = 0;

    /**
     * @param  Closure(Scene): void  $onScene
     */
    public function __construct(
        string $timesPath,
        private readonly float $sourceRate,
        private readonly int $framesPerOutputFrame,
        private readonly Closure $onScene,
    ) {
        $this->timesFile = new SplFileObject($timesPath, 'c+');
    }

    public function read(string $starts): void
    {
        foreach ($this->completeLines($this->unreadStarts, $starts) as $start) {
            $this->starts[] = Scene::startingFrame((int) $start, $this->framesPerOutputFrame);
        }

        foreach ($this->completeLines($this->unreadTimes, $this->newTimes()) as $time) {
            $this->times[] = (float) $time;
        }

        while (isset($this->starts[$this->reported + 1]) && isset($this->times[$this->starts[$this->reported + 1]])) {
            $this->report(Scene::between(
                number: $this->reported,
                start: $this->starts[$this->reported],
                end: $this->starts[$this->reported + 1],
                times: $this->times,
                sourceRate: $this->sourceRate,
                framesPerOutputFrame: $this->framesPerOutputFrame,
            ));
        }
    }

    /**
     * @param  iterable<Scene>  $scenes
     */
    public function finish(iterable $scenes): void
    {
        foreach ($scenes as $scene) {
            if ($scene->number >= $this->reported) {
                $this->report($scene);
            }
        }
    }

    private function report(Scene $scene): void
    {
        $this->reported++;
        ($this->onScene)($scene);
    }

    private function newTimes(): string
    {
        $times = '';

        while (($part = (string) $this->timesFile->fread(65_536)) !== '') {
            $times .= $part;
        }

        return $times;
    }

    /**
     * @return Collection<int, string>
     */
    private function completeLines(string &$unread, string $output): Collection
    {
        $lines = Str::of($unread.$output)->explode("\n");
        $unread = (string) $lines->pop();

        return $lines;
    }
}

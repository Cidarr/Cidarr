<?php

namespace App\Data;

final readonly class SceneEncodeResult
{
    public function __construct(
        public FfmpegCommand $command,
        public int $sceneCount,
        public float $lowestCrf,
        public float $highestCrf,
        public float $vmaf,
        public int $steps,
    ) {}
}

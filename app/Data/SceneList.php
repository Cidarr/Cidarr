<?php

namespace App\Data;

use Illuminate\Support\Collection;

final readonly class SceneList
{
    /**
     * @param  Collection<int, Scene>  $scenes
     */
    public function __construct(
        public Collection $scenes,
        public float $videoStart,
    ) {}
}

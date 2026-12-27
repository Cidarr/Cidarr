<?php

namespace App\Data;

final readonly class SmartQualityResult
{
    public function __construct(
        public int $crf,
        public ?float $vmaf,
        public int $sampleCount,
        public bool $usedFallback = false,
    ) {}
}

<?php

namespace App\Data;

final readonly class PlannedExternalSubtitle
{
    public function __construct(
        public int $source,
        public string $codec,
        public string $ffmpegFormat,
        public string $fileName,
        public string $step,
    ) {}
}

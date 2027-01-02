<?php

namespace App\Data;

use App\Actions\MapArrPath;

final readonly class MediaServerItem
{
    public function __construct(
        public string $id,
        public string $path,
    ) {}

    public function isAt(string $path): bool
    {
        return MapArrPath::normalize($this->path) === MapArrPath::normalize($path);
    }

    public function contains(string $path): bool
    {
        return MapArrPath::isWithin($path, $this->path);
    }
}

<?php

namespace App\Data;

use App\Actions\MapArrPath;

final readonly class MediaServerLibraryFolder
{
    public function __construct(
        public string $libraryId,
        public string $path,
    ) {}

    public function contains(string $path): bool
    {
        return MapArrPath::isWithin($path, $this->path);
    }
}

<?php

namespace App\Data;

final readonly class DockerImage
{
    /**
     * @param  array<string, int>  $parts  the size of each part by its digest
     */
    public function __construct(
        public string $digest,
        public string $mediaType,
        public string $manifest,
        public array $parts,
    ) {}
}

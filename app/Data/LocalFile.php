<?php

namespace App\Data;

use Illuminate\Support\Facades\File;

final readonly class LocalFile
{
    public function __construct(
        public string $path,
        public int $size,
        public int $modifiedAt,
    ) {}

    public static function at(string $path): ?self
    {
        clearstatcache(true, $path);

        return File::isFile($path) ? new self($path, File::size($path), File::lastModified($path)) : null;
    }

    public function isUnchanged(): bool
    {
        $current = self::at($this->path);

        return $current?->size === $this->size && $current->modifiedAt === $this->modifiedAt;
    }
}

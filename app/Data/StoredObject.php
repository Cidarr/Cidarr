<?php

namespace App\Data;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Fluent;

final readonly class StoredObject
{
    public function __construct(
        public string $key,
        public int $size,
        public ?int $modifiedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        $values = new Fluent($values);

        return new self(
            key: $values->string('key')->toString(),
            size: $values->integer('size'),
            modifiedAt: $values->get('modified_at') !== null ? $values->integer('modified_at') : null,
        );
    }

    public function isCopyOf(LocalFile $file): bool
    {
        return $this->size === $file->size
            && $this->modifiedAt === $file->modifiedAt
            && File::extension($this->key) === File::extension($file->path);
    }

    public function isUploadedByCidarr(): bool
    {
        return $this->modifiedAt !== null;
    }

    /**
     * @return array{key: string, size: int, modified_at: int|null}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'size' => $this->size, 'modified_at' => $this->modifiedAt];
    }
}

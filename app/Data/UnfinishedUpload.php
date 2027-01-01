<?php

namespace App\Data;

use Illuminate\Support\Fluent;

final readonly class UnfinishedUpload
{
    public function __construct(
        public string $key,
        public string $uploadId,
        public int $size,
        public int $modifiedAt,
        public int $partSize,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        $values = new Fluent($values);

        return new self(
            key: $values->string('key')->toString(),
            uploadId: $values->string('upload_id')->toString(),
            size: $values->integer('size'),
            modifiedAt: $values->integer('modified_at'),
            partSize: $values->integer('part_size'),
        );
    }

    public function continues(LocalFile $file, string $key): bool
    {
        return $this->key === $key && $this->size === $file->size && $this->modifiedAt === $file->modifiedAt;
    }

    /**
     * @return array{key: string, upload_id: string, size: int, modified_at: int, part_size: int}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'upload_id' => $this->uploadId,
            'size' => $this->size,
            'modified_at' => $this->modifiedAt,
            'part_size' => $this->partSize,
        ];
    }
}

<?php

namespace App\Data;

use Illuminate\Support\Fluent;

final readonly class ArrMediaFile
{
    public function __construct(
        public int $arrFileId,
        public string $path,
        public ?int $size,
        public ?string $quality,
    ) {}

    /**
     * @param  Fluent<string, mixed>  $json
     */
    public static function fromJson(Fluent $json): ?self
    {
        $id = $json->integer('id');
        $path = trim($json->string('path')->toString());

        if ($id <= 0 || $path === '') {
            return null;
        }

        $quality = $json->get('quality.quality.name');

        return new self(
            arrFileId: $id,
            path: $path,
            size: $json->has('size') ? $json->integer('size') : null,
            quality: is_string($quality) && trim($quality) !== '' ? trim($quality) : null,
        );
    }
}

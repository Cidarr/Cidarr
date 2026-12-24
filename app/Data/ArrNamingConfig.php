<?php

namespace App\Data;

use Illuminate\Support\Str;

final readonly class ArrNamingConfig
{
    /**
     * @param  array<int, string>  $formats
     */
    public function __construct(
        public bool $renamesFiles,
        public array $formats,
    ) {}

    /**
     * @return array<int, string>
     */
    public function mediaInfoTokens(): array
    {
        if (! $this->renamesFiles) {
            return [];
        }

        return collect($this->formats)
            ->flatMap(fn (string $format): array => Str::matchAll('/\{MediaInfo[^}]*\}/i', $format)->all())
            ->unique(fn (string $token): string => Str::lower($token))
            ->values()
            ->all();
    }
}

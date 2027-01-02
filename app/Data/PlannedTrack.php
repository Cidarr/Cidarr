<?php

namespace App\Data;

use App\Support\LanguageCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class PlannedTrack
{
    public const string SPECIFIER = '{track}';

    /**
     * @param  'v'|'a'|'s'  $type
     * @param  array<int, string>  $options
     */
    public function __construct(
        public string $type,
        public int $source,
        public array $options,
        public string $step,
        public bool $replacesSource = false,
        public bool $dropped = false,
        public bool $enabled = true,
        public ?string $mapSource = null,
        public ?string $filterComplex = null,
        public ?string $filterBeforeOverlay = null,
        public bool $needsStrictUnofficial = false,
        public bool $twoPass = false,
    ) {}

    /**
     * @param  'v'|'a'|'s'  $type
     */
    public static function drop(string $type, int $source, string $step): self
    {
        return new self(type: $type, source: $source, options: [], step: $step, dropped: true);
    }

    /**
     * @return array<int, string>
     */
    public static function titleOptions(?string $title): array
    {
        return $title === null ? [] : [
            '-metadata:s:'.self::SPECIFIER, "handler_name={$title}", // the track name in MP4 files for players that do not read the name tag
            '-metadata:s:'.self::SPECIFIER, "title={$title}", // ffmpeg copies the source title into the MP4 name tag, which Jellyfin prefers over handler_name, unless it is set here
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function languageOptions(?string $language): array
    {
        if ($language === null) {
            return [];
        }

        $canonical = LanguageCode::normalize($language) ?? 'und';

        return $language === $canonical
            ? []
            : ['-metadata:s:'.self::SPECIFIER, "language={$canonical}"];
    }

    /**
     * @return Collection<int, string>
     */
    public function optionsAt(int $position): Collection
    {
        return collect($this->options)->map(fn (string $option): string => Str::replace(self::SPECIFIER, "{$this->type}:{$position}", $option));
    }
}

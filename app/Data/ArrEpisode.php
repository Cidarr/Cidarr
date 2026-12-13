<?php

namespace App\Data;

use Illuminate\Support\Carbon;
use Illuminate\Support\Fluent;
use Throwable;

final readonly class ArrEpisode
{
    public function __construct(
        public int $arrId,
        public int $seriesArrId,
        public ?int $episodeFileId,
        public int $seasonNumber,
        public int $episodeNumber,
        public ?string $title,
        public ?Carbon $airDateUtc,
        public bool $monitored,
        public ?string $overview = null,
    ) {}

    /**
     * @param  Fluent<string, mixed>  $json
     */
    public static function fromJson(Fluent $json): self
    {
        $episodeFileId = $json->integer('episodeFileId');
        $title = $json->get('title');
        $overview = $json->get('overview');

        return new self(
            arrId: $json->integer('id'),
            seriesArrId: $json->integer('seriesId'),
            episodeFileId: $episodeFileId > 0 ? $episodeFileId : null,
            seasonNumber: max(0, $json->integer('seasonNumber')),
            episodeNumber: max(0, $json->integer('episodeNumber')),
            title: is_string($title) && trim($title) !== '' ? trim($title) : null,
            airDateUtc: self::parseDate($json->get('airDateUtc')),
            monitored: $json->boolean('monitored', true),
            overview: is_string($overview) && trim($overview) !== '' ? trim($overview) : null,
        );
    }

    private static function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}

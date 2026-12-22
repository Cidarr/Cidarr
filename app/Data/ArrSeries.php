<?php

namespace App\Data;

use Illuminate\Support\Carbon;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Throwable;

final readonly class ArrSeries
{
    public function __construct(
        public int $arrId,
        public string $title,
        public string $sortTitle,
        public ?int $year,
        public ?string $network,
        public ?string $status,
        public ?string $seriesType,
        public ?string $overview,
        public ?int $tvdbId,
        public ?string $imdbId,
        public ?string $titleSlug,
        public ?string $posterUrl,
        public ?string $path,
        public ?string $rootFolderPath,
        public bool $monitored,
        public ?Carbon $addedAt,
        /** @var array<int, int> */
        public array $tagIds = [],
    ) {}

    /**
     * @param  Fluent<string, mixed>  $json
     */
    public static function fromJson(Fluent $json): self
    {
        $title = trim($json->string('title')->toString());
        $sortTitle = trim($json->string('sortTitle')->toString());

        return new self(
            arrId: $json->integer('id'),
            title: $title,
            sortTitle: $sortTitle !== '' ? $sortTitle : Str::lower($title),
            year: self::positiveInt($json, 'year'),
            network: self::nullableString($json, 'network'),
            status: self::nullableString($json, 'status'),
            seriesType: self::nullableString($json, 'seriesType'),
            overview: self::nullableString($json, 'overview'),
            tvdbId: self::positiveInt($json, 'tvdbId'),
            imdbId: self::nullableString($json, 'imdbId'),
            titleSlug: self::nullableString($json, 'titleSlug'),
            posterUrl: ArrMovie::posterUrl($json),
            path: self::nullableString($json, 'path'),
            rootFolderPath: self::nullableString($json, 'rootFolderPath'),
            monitored: $json->boolean('monitored', true),
            addedAt: self::parseDate($json->get('added')),
            tagIds: ArrMovie::tagIds($json),
        );
    }

    /**
     * @param  Fluent<string, mixed>  $json
     */
    private static function nullableString(Fluent $json, string $key): ?string
    {
        $value = $json->get($key);

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  Fluent<string, mixed>  $json
     */
    private static function positiveInt(Fluent $json, string $key): ?int
    {
        $value = $json->integer($key);

        return $value > 0 ? $value : null;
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

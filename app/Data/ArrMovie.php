<?php

namespace App\Data;

use Illuminate\Support\Carbon;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Throwable;

final readonly class ArrMovie
{
    public function __construct(
        public int $arrId,
        public string $title,
        public string $sortTitle,
        public ?int $year,
        public ?string $studio,
        public ?string $status,
        public ?string $overview,
        public ?int $tmdbId,
        public ?string $imdbId,
        public ?string $titleSlug,
        public ?string $posterUrl,
        public ?string $path,
        public ?string $rootFolderPath,
        public bool $monitored,
        public ?Carbon $addedAt,
        public ?ArrMediaFile $movieFile,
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
        $movieFileData = $json->get('movieFile');

        return new self(
            arrId: $json->integer('id'),
            title: $title,
            sortTitle: $sortTitle !== '' ? $sortTitle : Str::lower($title),
            year: self::positiveInt($json, 'year'),
            studio: self::nullableString($json, 'studio'),
            status: self::nullableString($json, 'status'),
            overview: self::nullableString($json, 'overview'),
            tmdbId: self::positiveInt($json, 'tmdbId'),
            imdbId: self::nullableString($json, 'imdbId'),
            titleSlug: self::nullableString($json, 'titleSlug'),
            posterUrl: self::posterUrl($json),
            path: self::nullableString($json, 'path'),
            rootFolderPath: self::nullableString($json, 'rootFolderPath'),
            monitored: $json->boolean('monitored', true),
            addedAt: self::parseDate($json->get('added')),
            movieFile: is_array($movieFileData) ? ArrMediaFile::fromJson(new Fluent($movieFileData)) : null,
            tagIds: self::tagIds($json),
        );
    }

    /**
     * @param  Fluent<string, mixed>  $json
     * @return array<int, int>
     */
    public static function tagIds(Fluent $json): array
    {
        $tags = $json->get('tags');

        if (! is_array($tags)) {
            return [];
        }

        return collect($tags)
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Fluent<string, mixed>  $json
     */
    public static function posterUrl(Fluent $json): ?string
    {
        $images = $json->get('images');

        if (is_array($images)) {
            $poster = collect($images)
                ->filter(fn (mixed $image): bool => is_array($image) && ($image['coverType'] ?? null) === 'poster')
                ->map(fn (array $image): ?string => is_string($image['remoteUrl'] ?? null) && trim($image['remoteUrl']) !== '' ? trim($image['remoteUrl']) : null)
                ->filter()
                ->first();

            if ($poster !== null) {
                return $poster;
            }
        }

        return self::nullableString($json, 'remotePoster');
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

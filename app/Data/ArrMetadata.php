<?php

namespace App\Data;

use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;

final readonly class ArrMetadata
{
    private const array FIELDS = ['title', 'originalTitle', 'sortTitle', 'year', 'status', 'network', 'studio', 'seasonNumber', 'episodeNumber', 'airDate', 'overview', 'certification', 'genres', 'tmdbId', 'tvdbId', 'imdbId'];

    private const array UNKNOWN_WHEN_ZERO = ['year', 'tmdbId', 'tvdbId'];

    private const array RELEASE_DATES = ['inCinemas', 'releaseDate', 'digitalRelease', 'physicalRelease', 'firstAired'];

    private const array ADDED_DATES = ['movieFile.dateAdded', 'episodeFile.dateAdded', 'added'];

    private const array RATINGS = ['ratings.value', 'ratings.tmdb.value', 'ratings.imdb.value'];

    private const array IMAGES = ['poster', 'fanart', 'clearlogo', 'screenshot'];

    /**
     * @param  Collection<string, mixed>  $values
     */
    private function __construct(private Collection $values) {}

    /**
     * @param  Fluent<string, mixed>  $json
     */
    public static function fromJson(Fluent $json): self
    {
        return new self(collect($json->toArray())
            ->only(self::FIELDS)
            ->reject(fn (mixed $value, string $field): bool => $value === 0 && in_array($field, self::UNKNOWN_WHEN_ZERO, true))
            ->merge([
                'releaseDate' => Str::before((string) self::firstFilled($json, self::RELEASE_DATES), 'T'),
                'dateAdded' => self::firstFilled($json, self::ADDED_DATES),
                'rating' => self::firstFilled($json, self::RATINGS),
                'collection' => $json->collect('collection')->only(['title', 'tmdbId'])->all(),
                'images' => self::imagesOf($json),
                'seasons' => $json->collect('seasons')
                    ->map(fn (array $season): array => [
                        ...collect($season)->only(['seasonNumber', 'title'])->filter(fn (mixed $value): bool => filled($value))->all(),
                        'images' => self::imagesOf(new Fluent($season)),
                    ])
                    ->filter(fn (array $season): bool => $season['images'] !== [])
                    ->values()
                    ->all(),
            ])
            ->reject(fn (mixed $value): bool => blank($value)));
    }

    /**
     * @param  Fluent<string, mixed>  $json
     * @param  array<int, string>  $keys
     */
    private static function firstFilled(Fluent $json, array $keys): mixed
    {
        return collect($keys)->map(fn (string $key): mixed => $json->get($key))->first(fn (mixed $value): bool => filled($value) && $value !== 0 && $value !== 0.0);
    }

    /**
     * @param  Fluent<string, mixed>  $json
     * @return array<string, string>
     */
    private static function imagesOf(Fluent $json): array
    {
        return $json->collect('images')->pluck('remoteUrl', 'coverType')->only(self::IMAGES)->filter()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->values->all();
    }
}

<?php

namespace App\Actions;

use App\Data\PlaybackProfile;
use App\Data\ResolvedProfile;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use Illuminate\Support\Collection;

final class ResolveMediaProfile
{
    /**
     * @param  Collection<int, Profile>|null  $profiles
     */
    public function forMovie(Movie $movie, ?Collection $profiles = null): ResolvedProfile
    {
        return $this->resolve($movie->profile_id, $movie->arr_tags, $profiles);
    }

    /**
     * @param  Collection<int, Profile>|null  $profiles
     */
    public function forSeries(Series $series, ?Collection $profiles = null): ResolvedProfile
    {
        return $this->resolve($series->profile_id, $series->arr_tags, $profiles);
    }

    /**
     * @param  Collection<int, Profile>|null  $profiles
     */
    public function forMediaFile(MediaFile $mediaFile, ?Collection $profiles = null): ResolvedProfile
    {
        $mediaFile->loadMissing(['movie', 'episodes.series']);

        if ($mediaFile->movie !== null) {
            return $this->forMovie($mediaFile->movie, $profiles);
        }

        $series = $mediaFile->episodes->first()?->series;

        if ($series !== null) {
            return $this->forSeries($series, $profiles);
        }

        return $this->resolve(null, null, $profiles);
    }

    /**
     * @param  array<int, string>|null  $arrTags
     * @param  Collection<int, Profile>|null  $profiles
     */
    public function resolve(?int $manualProfileId, ?array $arrTags, ?Collection $profiles = null): ResolvedProfile
    {
        $all = $profiles ?? Profile::query()->orderBy('name')->get();

        if ($manualProfileId !== null) {
            $manual = $all->firstWhere('id', $manualProfileId);

            if ($manual !== null) {
                return new ResolvedProfile(
                    profile: $manual,
                    playback: $manual->toPlaybackProfile(),
                    source: 'manual',
                );
            }
        }

        $normalizedTags = Profile::normalizeTags($arrTags);

        if ($normalizedTags !== []) {
            foreach ($all->sortBy('name') as $candidate) {
                $candidateTags = Profile::normalizeTags($candidate->arr_tags);

                if ($candidateTags === []) {
                    continue;
                }

                $matched = collect($normalizedTags)
                    ->first(fn (string $tag): bool => in_array($tag, $candidateTags, true));

                if ($matched !== null) {
                    return new ResolvedProfile(
                        profile: $candidate,
                        playback: $candidate->toPlaybackProfile(),
                        source: 'tag',
                        matchedTag: $matched,
                    );
                }
            }
        }

        $default = $all->firstWhere('is_default', true) ?? $all->sortBy('id')->first();

        return new ResolvedProfile(
            profile: $default,
            playback: $default !== null ? $default->toPlaybackProfile() : PlaybackProfile::universal(),
            source: 'default',
        );
    }
}

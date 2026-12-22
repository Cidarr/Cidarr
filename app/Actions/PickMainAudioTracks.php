<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\MediaInfo;
use App\Support\LanguageCode;
use Illuminate\Support\Collection;

final class PickMainAudioTracks
{
    public const string UNKNOWN_LANGUAGE = 'und';

    /**
     * @return Collection<string, AudioStream>
     */
    public function handle(MediaInfo $info): Collection
    {
        return $this->handleStreams($info->audioStreams);
    }

    /**
     * @param  Collection<int, AudioStream>  $streams
     * @return Collection<string, AudioStream>
     */
    public function handleStreams(Collection $streams): Collection
    {
        $mainTracks = $streams
            ->reject(fn (AudioStream $stream): bool => $stream->isSecondary())
            ->groupBy(fn (AudioStream $stream): string => self::languageKey($stream->language))
            ->map(fn (Collection $group): AudioStream => $this->best($group));

        if ($mainTracks->isEmpty() && $streams->isNotEmpty()) {
            $best = $this->best($streams);

            return collect([self::languageKey($best->language) => $best]);
        }

        return $mainTracks;
    }

    public static function languageKey(?string $language): string
    {
        return LanguageCode::normalize($language) ?? self::UNKNOWN_LANGUAGE;
    }

    public static function languageName(string $language): string
    {
        return $language === self::UNKNOWN_LANGUAGE ? 'No language' : LanguageCode::label($language);
    }

    /**
     * @param  Collection<int, AudioStream>  $streams
     */
    private function best(Collection $streams): AudioStream
    {
        return $streams
            ->sortBy([
                fn (AudioStream $a, AudioStream $b): int => $b->disposition->default <=> $a->disposition->default,
                fn (AudioStream $a, AudioStream $b): int => $b->channels <=> $a->channels,
                fn (AudioStream $a, AudioStream $b): int => $a->index <=> $b->index,
            ])
            ->firstOrFail();
    }
}

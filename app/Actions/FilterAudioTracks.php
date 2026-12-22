<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\PlaybackProfile;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Support\LanguageCode;
use Illuminate\Support\Collection;

final class FilterAudioTracks
{
    public function __construct(
        private readonly PickMainAudioTracks $pickMainAudioTracks = new PickMainAudioTracks,
    ) {}

    /**
     * @param  Collection<int, AudioStream>  $streams
     * @return array{
     *     kept: Collection<int, AudioStream>,
     *     dropped: Collection<int, array{stream: AudioStream, reason: string}>,
     *     languageFallback: bool,
     *     languageFallbackLanguage: string|null
     * }
     */
    public function handle(Collection $streams, PlaybackProfile $profile): array
    {
        if ($streams->isEmpty()) {
            return [
                'kept' => $streams->values(),
                'dropped' => collect([]),
                'languageFallback' => false,
                'languageFallbackLanguage' => null,
            ];
        }

        $languageActive = $profile->audioLanguageMode !== AudioLanguageMode::All && $profile->audioLanguages !== [];
        $languageDropReasons = $languageActive
            ? $streams
                ->mapWithKeys(fn (AudioStream $stream): array => [$stream->index => $this->languageDropReason($stream, $profile)])
                ->filter(fn (?string $reason): bool => $reason !== null)
            : collect([]);

        $languageFallback = $languageActive && $languageDropReasons->count() === $streams->count();
        $languageFallbackLanguage = null;

        if ($languageFallback) {
            $primary = $this->bestTrack($streams);
            $fallbackKey = PickMainAudioTracks::languageKey($primary->language);
            $languageFallbackLanguage = $fallbackKey === PickMainAudioTracks::UNKNOWN_LANGUAGE ? null : $fallbackKey;

            $languageDropReasons = $streams
                ->reject(fn (AudioStream $stream): bool => PickMainAudioTracks::languageKey($stream->language) === $fallbackKey)
                ->mapWithKeys(fn (AudioStream $stream): array => [$stream->index => $this->fallbackLanguageDropReason($stream)]);
        }

        $afterLanguage = $streams
            ->reject(fn (AudioStream $stream): bool => $languageDropReasons->has($stream->index))
            ->values();

        if ($profile->keepMainAudioOnly) {
            $keptIds = $this->mainOnlyKeptIds($afterLanguage, $profile);
            $extraDropReasons = $afterLanguage
                ->reject(fn (AudioStream $stream): bool => $keptIds->contains($stream->index))
                ->mapWithKeys(fn (AudioStream $stream): array => [$stream->index => $this->extraDropReason($stream)]);

            $kept = $afterLanguage
                ->filter(fn (AudioStream $stream): bool => $keptIds->contains($stream->index))
                ->values();

            $dropReasons = $languageDropReasons->union($extraDropReasons);
        } else {
            $secondaryDropReasons = $afterLanguage
                ->mapWithKeys(fn (AudioStream $stream): array => [$stream->index => $this->secondaryDropReason($stream, $profile)])
                ->filter(fn (?string $reason): bool => $reason !== null);

            $kept = $afterLanguage
                ->reject(fn (AudioStream $stream): bool => $secondaryDropReasons->has($stream->index))
                ->values();

            if ($kept->isEmpty()) {
                $fallback = $this->bestTrack($afterLanguage);
                $kept = collect([$fallback]);
                $secondaryDropReasons = $secondaryDropReasons->forget($fallback->index);
            }

            $dropReasons = $languageDropReasons->union($secondaryDropReasons);
        }

        $dropped = $streams
            ->filter(fn (AudioStream $stream): bool => $dropReasons->has($stream->index))
            ->map(fn (AudioStream $stream): array => [
                'stream' => $stream,
                'reason' => (string) $dropReasons->get($stream->index),
            ])
            ->values();

        return [
            'kept' => $kept,
            'dropped' => $dropped,
            'languageFallback' => $languageFallback,
            'languageFallbackLanguage' => $languageFallbackLanguage,
        ];
    }

    /**
     * @param  Collection<int, AudioStream>  $streams
     * @return Collection<int, int>
     */
    private function mainOnlyKeptIds(Collection $streams, PlaybackProfile $profile): Collection
    {
        $mainTracks = $this->pickMainAudioTracks->handleStreams($streams);
        $keptIds = $mainTracks->map(fn (AudioStream $stream): int => $stream->index)->values();

        if ($profile->audioMode !== AudioMode::Universal) {
            return $keptIds;
        }

        $companionIds = $mainTracks
            ->map(function (AudioStream $main, string $language) use ($streams): ?int {
                if ($main->channels <= 2) {
                    $surround = $streams
                        ->filter(fn (AudioStream $stream): bool => $stream->index !== $main->index
                            && ! $stream->isSecondary()
                            && $stream->channels > 2
                            && PickMainAudioTracks::languageKey($stream->language) === $language)
                        ->sortBy([
                            fn (AudioStream $a, AudioStream $b): int => $b->channels <=> $a->channels,
                            fn (AudioStream $a, AudioStream $b): int => $a->index <=> $b->index,
                        ])
                        ->first();

                    return $main->isAacStereo() && $surround !== null ? $surround->index : null;
                }

                $aacStereo = $streams
                    ->filter(fn (AudioStream $stream): bool => $stream->index !== $main->index
                        && ! $stream->isSecondary()
                        && $stream->isAacStereo()
                        && PickMainAudioTracks::languageKey($stream->language) === $language)
                    ->sortBy([
                        fn (AudioStream $a, AudioStream $b): int => $b->disposition->default <=> $a->disposition->default,
                        fn (AudioStream $a, AudioStream $b): int => $a->index <=> $b->index,
                    ])
                    ->first();

                return $aacStereo?->index;
            })
            ->filter(fn (?int $id): bool => $id !== null)
            ->values();

        return $keptIds->concat($companionIds)->unique()->values();
    }

    private function languageDropReason(AudioStream $stream, PlaybackProfile $profile): ?string
    {
        $language = LanguageCode::normalize($stream->language);

        if ($profile->audioLanguageMode === AudioLanguageMode::Keep) {
            if ($language !== null && in_array($language, $profile->audioLanguages, true)) {
                return null;
            }

            return $language === null
                ? "Audio {$stream->describe()} has no language tag; it will be dropped."
                : "Audio {$stream->describe()} is in ".LanguageCode::label($language).'; it will be dropped.';
        }

        if ($profile->audioLanguageMode === AudioLanguageMode::Skip && $language !== null && in_array($language, $profile->audioLanguages, true)) {
            return "Audio {$stream->describe()} is in ".LanguageCode::label($language).'; it will be dropped.';
        }

        return null;
    }

    private function fallbackLanguageDropReason(AudioStream $stream): string
    {
        $language = LanguageCode::normalize($stream->language);

        return $language === null
            ? "Audio {$stream->describe()} has no language tag; it will be dropped."
            : "Audio {$stream->describe()} is in ".LanguageCode::label($language).'; it will be dropped.';
    }

    private function extraDropReason(AudioStream $stream): string
    {
        if ($stream->isCommentary()) {
            return "Audio {$stream->describe()} is a commentary track; it will be dropped.";
        }

        if ($stream->isAccessibility()) {
            return "Audio {$stream->describe()} is an accessibility track; it will be dropped.";
        }

        return "Audio {$stream->describe()} is an extra audio track; it will be dropped.";
    }

    private function secondaryDropReason(AudioStream $stream, PlaybackProfile $profile): ?string
    {
        if ($profile->dropCommentary && $stream->isCommentary()) {
            return "Audio {$stream->describe()} is a commentary track; it will be dropped.";
        }

        if ($profile->dropAccessibility && $stream->isAccessibility()) {
            return "Audio {$stream->describe()} is an accessibility track; it will be dropped.";
        }

        return null;
    }

    /**
     * @param  Collection<int, AudioStream>  $streams
     */
    private function bestTrack(Collection $streams): AudioStream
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

<?php

namespace App\Actions;

use App\Data\PlaybackProfile;
use App\Data\SubtitleStream;
use App\Enums\ContainerFormat;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Support\LanguageCode;
use App\Support\MediaLabel;
use Illuminate\Support\Collection;

final class FilterSubtitleTracks
{
    /**
     * @param  Collection<int, SubtitleStream>  $streams
     * @return array{
     *     kept: Collection<int, SubtitleStream>,
     *     dropped: Collection<int, array{stream: SubtitleStream, reason: string}>
     * }
     */
    public function handle(Collection $streams, PlaybackProfile $profile): array
    {
        if ($streams->isEmpty()) {
            return [
                'kept' => $streams->values(),
                'dropped' => collect([]),
            ];
        }

        if ($profile->subtitleMode === SubtitleMode::Remove) {
            return [
                'kept' => collect([]),
                'dropped' => $streams
                    ->map(fn (SubtitleStream $stream): array => [
                        'stream' => $stream,
                        'reason' => "Subtitle #{$stream->index} will be removed by this profile.",
                    ])
                    ->values(),
            ];
        }

        $languageActive = $profile->subtitleLanguageMode !== SubtitleLanguageMode::All && $profile->subtitleLanguages !== [];
        $dropAss = $profile->container === ContainerFormat::Mp4
            && $profile->subtitleMode === SubtitleMode::Embedded
            && $profile->dropAssSubtitles;

        if (! $languageActive && ! $dropAss && ! $profile->keepMainSubtitleOnly) {
            return [
                'kept' => $streams->values(),
                'dropped' => collect([]),
            ];
        }

        $dropReasons = $streams
            ->mapWithKeys(fn (SubtitleStream $stream): array => [
                $stream->index => ($dropAss && in_array($stream->codec, ['ass', 'ssa'], true))
                    ? "Subtitle #{$stream->index} is ".MediaLabel::codec($stream->codec).'; MP4 strips its styling, so it will be dropped.'
                    : ($languageActive ? $this->languageDropReason($stream, $profile) : null),
            ])
            ->filter(fn (?string $reason): bool => $reason !== null);

        if ($profile->keepMainSubtitleOnly) {
            $remaining = $streams->reject(fn (SubtitleStream $stream): bool => $dropReasons->has($stream->index));
            $dropReasons = $dropReasons->union($this->extraDropReasons($remaining, $profile));
        }

        return [
            'kept' => $streams
                ->reject(fn (SubtitleStream $stream): bool => $dropReasons->has($stream->index))
                ->values(),
            'dropped' => $streams
                ->filter(fn (SubtitleStream $stream): bool => $dropReasons->has($stream->index))
                ->map(fn (SubtitleStream $stream): array => [
                    'stream' => $stream,
                    'reason' => (string) $dropReasons->get($stream->index),
                ])
                ->values(),
        ];
    }

    /**
     * Pick the single forced image subtitle to burn in when video is re-encoded and image subs would otherwise be dropped.
     *
     * @param  Collection<int, SubtitleStream>  $keptSubtitles
     */
    public function pickForcedImageToBurn(Collection $keptSubtitles, PlaybackProfile $profile, ?string $primaryAudioLanguage = null): ?SubtitleStream
    {
        if (! $profile->burnForcedImageSubtitles || $profile->subtitleMode === SubtitleMode::Remove) {
            return null;
        }

        $imageSubsWouldDrop = $profile->subtitleMode === SubtitleMode::External
            || $profile->container->value === 'mp4';

        if (! $imageSubsWouldDrop) {
            return null;
        }

        $forcedImages = $keptSubtitles
            ->filter(fn (SubtitleStream $stream): bool => ! $stream->isText() && $stream->disposition->forced)
            ->values();

        if ($forcedImages->isEmpty()) {
            return null;
        }

        if ($primaryAudioLanguage !== null) {
            $primaryNormalized = LanguageCode::normalize($primaryAudioLanguage);

            if ($primaryNormalized !== null) {
                $matched = $forcedImages->first(
                    fn (SubtitleStream $stream): bool => LanguageCode::normalize($stream->language) === $primaryNormalized,
                );

                if ($matched !== null) {
                    return $matched;
                }
            }
        }

        return $forcedImages->first();
    }

    /**
     * @param  Collection<int, SubtitleStream>  $streams
     * @return Collection<int, string>
     */
    private function extraDropReasons(Collection $streams, PlaybackProfile $profile): Collection
    {
        $keepsImages = $profile->container === ContainerFormat::Mkv && $profile->subtitleMode === SubtitleMode::Embedded;

        return $streams
            ->reject(fn (SubtitleStream $stream): bool => $stream->isForced())
            ->filter(fn (SubtitleStream $stream): bool => $keepsImages || $stream->isText())
            ->filter(fn (SubtitleStream $stream): bool => LanguageCode::normalize($stream->language) !== null)
            ->groupBy(fn (SubtitleStream $stream): string => (string) LanguageCode::normalize($stream->language))
            ->flatMap(fn (Collection $sameLanguage): Collection => $sameLanguage
                ->sortBy([
                    fn (SubtitleStream $a, SubtitleStream $b): int => $a->isCommentary() <=> $b->isCommentary(),
                    fn (SubtitleStream $a, SubtitleStream $b): int => $a->isHearingImpaired() <=> $b->isHearingImpaired(),
                    fn (SubtitleStream $a, SubtitleStream $b): int => $b->isText() <=> $a->isText(),
                    fn (SubtitleStream $a, SubtitleStream $b): int => $b->disposition->default <=> $a->disposition->default,
                    fn (SubtitleStream $a, SubtitleStream $b): int => $a->index <=> $b->index,
                ])
                ->skip(1))
            ->mapWithKeys(fn (SubtitleStream $stream): array => [$stream->index => $this->extraDropReason($stream)]);
    }

    private function extraDropReason(SubtitleStream $stream): string
    {
        return match (true) {
            $stream->isCommentary() => "Subtitle #{$stream->index} is a commentary track; it will be dropped.",
            $stream->isHearingImpaired() => "Subtitle #{$stream->index} is an SDH track; it will be dropped.",
            default => "Subtitle #{$stream->index} is an extra subtitle track; it will be dropped.",
        };
    }

    private function languageDropReason(SubtitleStream $stream, PlaybackProfile $profile): ?string
    {
        $language = LanguageCode::normalize($stream->language);

        if ($profile->subtitleLanguageMode === SubtitleLanguageMode::Keep) {
            if ($language !== null && in_array($language, $profile->subtitleLanguages, true)) {
                return null;
            }

            return $language === null
                ? "Subtitle #{$stream->index} has no language tag; it will be dropped."
                : "Subtitle #{$stream->index} is in ".LanguageCode::label($language).'; it will be dropped.';
        }

        if ($profile->subtitleLanguageMode === SubtitleLanguageMode::Skip && $language !== null && in_array($language, $profile->subtitleLanguages, true)) {
            return "Subtitle #{$stream->index} is in ".LanguageCode::label($language).'; it will be dropped.';
        }

        return null;
    }
}

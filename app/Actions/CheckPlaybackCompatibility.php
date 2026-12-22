<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\CompatibilityCheck;
use App\Data\CompatibilityProblem;
use App\Data\CompatibilityReport;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Data\SubtitleStream;
use App\Data\VideoStream;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ChromaSubsampling;
use App\Enums\ContainerFormat;
use App\Enums\ProblemArea;
use App\Support\MediaLabel;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

final readonly class CheckPlaybackCompatibility
{
    public const string FASTSTART_CHECK = 'Faststart';

    public const string H264_LEVEL_CHECK = 'H.264 level';

    public const string CLOSED_CAPTIONS_CHECK = 'Embedded captions';

    public function __construct(
        private PickMainAudioTracks $pickMainAudioTracks,
        private FilterAudioTracks $filterAudioTracks = new FilterAudioTracks,
    ) {}

    public function handle(MediaInfo $info, PlaybackProfile $profile): CompatibilityReport
    {
        $filteredAudio = $this->filterAudioTracks->handle($info->audioStreams, $profile);
        $mainAudioTracks = $this->pickMainAudioTracks->handleStreams($filteredAudio['kept']);
        $checks = $this->container($info, $profile)
            ->concat($this->video($info->primaryVideo(), $profile))
            ->concat($this->audio($info->audioStreams, $filteredAudio['kept'], $filteredAudio['dropped'], $mainAudioTracks, $profile))
            ->concat($this->subtitles($info->subtitleStreams, $profile))
            ->values();

        $problems = $checks
            ->reject(fn (CompatibilityCheck $check): bool => $check->passed)
            ->map(fn (CompatibilityCheck $check): CompatibilityProblem => new CompatibilityProblem($check->area, $check->detail))
            ->values();

        return new CompatibilityReport(
            profile: $profile,
            problems: $problems,
            mainAudioTracks: $mainAudioTracks,
            notes: $this->notes(
                $info->subtitleStreams,
                $profile,
                $filteredAudio['languageFallback'],
                $filteredAudio['languageFallbackLanguage'],
            ),
            checks: $checks,
        );
    }

    /**
     * @return Collection<int, CompatibilityCheck>
     */
    private function container(MediaInfo $info, PlaybackProfile $profile): Collection
    {
        if ($profile->container === ContainerFormat::Mkv) {
            return collect([
                $info->isMkv()
                    ? new CompatibilityCheck(ProblemArea::Container, 'Container', true, 'MKV')
                    : new CompatibilityCheck(
                        ProblemArea::Container,
                        'Container',
                        false,
                        'The container is '.($info->formats->first() !== null ? MediaLabel::container($info->formats->first()) : 'unknown').'; it needs to be MKV.',
                    ),
            ]);
        }

        $isQuickTime = Str::trim((string) $info->tag('major_brand')) === 'qt';

        $checks = collect([
            match (true) {
                ! $info->isMp4() => new CompatibilityCheck(
                    ProblemArea::Container,
                    'Container',
                    false,
                    'The container is '.($info->formats->first() !== null ? MediaLabel::container($info->formats->first()) : 'unknown').'; it needs to be MP4.',
                ),
                $isQuickTime => new CompatibilityCheck(
                    ProblemArea::Container,
                    'Container',
                    false,
                    'The container is QuickTime MOV; it needs to be MP4.',
                ),
                default => new CompatibilityCheck(ProblemArea::Container, 'Container', true, 'MP4'),
            },
        ]);

        if ($info->faststart !== null) {
            $checks->push(new CompatibilityCheck(
                ProblemArea::Container,
                self::FASTSTART_CHECK,
                $info->faststart,
                $info->faststart
                    ? 'Index at front of file'
                    : "The MP4's index sits at the end of the file, so players have to fetch the end before they can start.",
            ));
        }

        return $checks;
    }

    /**
     * @return Collection<int, CompatibilityCheck>
     */
    private function video(?VideoStream $video, PlaybackProfile $profile): Collection
    {
        if ($video === null) {
            return collect([
                new CompatibilityCheck(ProblemArea::Video, 'Video track', false, 'There is no video track.'),
            ]);
        }

        $isH264 = $video->codec === 'h264';
        $longSide = max($video->width, $video->height);
        $shortSide = min($video->width, $video->height);
        $frameRate = $video->frameRate?->value() ?? 0.0;
        $resolutionPassed = $profile->maxLongSide === null
            || $profile->maxShortSide === null
            || ($longSide <= $profile->maxLongSide && $shortSide <= $profile->maxShortSide);
        $frameRatePassed = $profile->maxFrameRate === null
            || $frameRate <= $profile->maxFrameRate + 0.01;
        $bitDepthPassed = $video->bitDepth === 8;
        $chromaPassed = $video->chromaSubsampling === ChromaSubsampling::Yuv420;
        $interlaced = $video->fieldOrder->isInterlaced() || $video->firstFrameInterlaced === true;
        $anamorphic = $video->isAnamorphic();

        $checks = collect([
            new CompatibilityCheck(
                ProblemArea::Video,
                'Video codec',
                $isH264,
                $isH264 ? 'H.264' : 'The video is '.MediaLabel::codec($video->codec).'; it needs to be H.264.',
            ),
        ]);

        if ($isH264) {
            $profilePassed = in_array($video->profile, $profile->videoProfiles, true);
            $profileLabel = $video->profile !== null && Str::trim($video->profile) !== '' ? $video->profile : null;
            $checks->push(new CompatibilityCheck(
                ProblemArea::Video,
                'H.264 profile',
                $profilePassed,
                match (true) {
                    $profilePassed => (string) $video->profile,
                    $profileLabel !== null => "H.264 profile {$profileLabel} isn't supported everywhere; it needs to be High, Main or Baseline.",
                    default => 'Unknown H.264 profile; it needs to be High, Main or Baseline.',
                },
            ));

            if ($video->level !== null) {
                $levelPassed = $video->level <= $profile->maxLevel;
                $checks->push(new CompatibilityCheck(
                    ProblemArea::Video,
                    self::H264_LEVEL_CHECK,
                    $levelPassed,
                    $levelPassed
                        ? "Level {$video->levelNumber()}"
                        : "H.264 level {$video->levelNumber()} is above ".($profile->maxLevel / 10).'.',
                ));
            }
        }

        $checks->push(
            new CompatibilityCheck(
                ProblemArea::Video,
                'Resolution',
                $resolutionPassed,
                $resolutionPassed
                    ? "{$video->width}×{$video->height}"
                    : "The resolution {$video->width}×{$video->height} is above {$profile->maxLongSide}×{$profile->maxShortSide}.",
            ),
            new CompatibilityCheck(
                ProblemArea::Video,
                'Frame rate',
                $frameRatePassed,
                $frameRatePassed
                    ? ($video->frameRate !== null ? Number::format($frameRate, maxPrecision: 3).' fps' : 'Unknown')
                    : 'The frame rate '.Number::format($frameRate, maxPrecision: 3).' fps is above '.Number::format((float) $profile->maxFrameRate).' fps.',
            ),
            new CompatibilityCheck(
                ProblemArea::Video,
                'Bit depth',
                $bitDepthPassed,
                $bitDepthPassed ? '8-bit' : "The video is {$video->bitDepth}-bit; it needs to be 8-bit.",
            ),
            new CompatibilityCheck(
                ProblemArea::Video,
                'Chroma',
                $chromaPassed,
                $chromaPassed ? '4:2:0' : "The chroma subsampling is {$video->chromaSubsampling->value}; it needs to be 4:2:0.",
            ),
            match (true) {
                $video->dynamicRange->isHdr() => new CompatibilityCheck(
                    ProblemArea::Video,
                    'Dynamic range',
                    false,
                    "The video is {$video->dynamicRange->value}; it needs to be tonemapped to SDR.",
                ),
                $video->colorPrimaries === 'bt2020' => new CompatibilityCheck(
                    ProblemArea::Video,
                    'Dynamic range',
                    false,
                    'The colours are BT.2020 (wide colour gamut); they need to be BT.709.',
                ),
                default => new CompatibilityCheck(
                    ProblemArea::Video,
                    'Dynamic range',
                    true,
                    $video->colorPrimaries === 'bt709' ? 'SDR (BT.709)' : 'SDR',
                ),
            },
            new CompatibilityCheck(
                ProblemArea::Video,
                'Scan type',
                ! $interlaced,
                $interlaced ? 'The video is interlaced; it needs to be deinterlaced.' : 'Progressive',
            ),
            new CompatibilityCheck(
                ProblemArea::Video,
                'Pixel aspect',
                ! $anamorphic,
                $anamorphic
                    ? "The pixels aren't square (aspect ratio {$video->sampleAspectRatio?->toString()}); the picture needs to be rescaled."
                    : 'Square pixels',
            ),
        );

        if ($video->hasClosedCaptions) {
            $checks->push(new CompatibilityCheck(
                ProblemArea::Video,
                self::CLOSED_CAPTIONS_CHECK,
                false,
                'The video has embedded closed captions; they need to be stripped.',
            ));
        }

        return $checks;
    }

    /**
     * @param  Collection<int, AudioStream>  $allStreams
     * @param  Collection<int, AudioStream>  $keptStreams
     * @param  Collection<int, array{stream: AudioStream, reason: string}>  $droppedStreams
     * @param  Collection<string, AudioStream>  $mainAudioTracks
     * @return Collection<int, CompatibilityCheck>
     */
    private function audio(
        Collection $allStreams,
        Collection $keptStreams,
        Collection $droppedStreams,
        Collection $mainAudioTracks,
        PlaybackProfile $profile,
    ): Collection {
        if ($allStreams->isEmpty()) {
            return collect([
                new CompatibilityCheck(ProblemArea::Audio, 'Audio', true, 'No audio tracks'),
            ]);
        }

        $checks = collect();

        foreach ($droppedStreams as $dropped) {
            $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'Audio track', false, $dropped['reason']));
        }

        if ($profile->audioMode === AudioMode::Copy) {
            if ($profile->container === ContainerFormat::Mkv) {
                $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'Audio', true, 'Audio copied untouched'));

                return $checks;
            }

            $incompatible = $keptStreams
                ->reject(fn (AudioStream $stream): bool => $stream->isMp4Muxable())
                ->map(fn (AudioStream $stream): string => "Audio {$stream->describe()} can't be stored in MP4; it will be converted.");

            if ($incompatible->isEmpty()) {
                $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'Audio', true, 'All audio tracks fit in MP4'));
            } else {
                foreach ($incompatible as $reason) {
                    $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'Audio codec', false, $reason));
                }
            }

            return $checks;
        }

        $default = $keptStreams->first(fn (AudioStream $stream): bool => $stream->disposition->default) ?? $keptStreams->firstOrFail();
        $mainStereo = $keptStreams->filter(fn (AudioStream $stream): bool => $stream->isAacStereo() && ! $stream->isSecondary());

        $missingStereo = $mainAudioTracks
            ->reject(fn (AudioStream $main, string $language): bool => $mainStereo->contains(
                fn (AudioStream $stream): bool => self::languageOf($stream) === $language,
            ))
            ->map(fn (AudioStream $main, string $language): string => 'There is no AAC stereo track '.self::languageScope($language).'; '
                .($main->channels <= 2 ? "audio {$main->describe()} will be converted to AAC." : "one will be made from {$main->describe()}."));

        $defaultLanguageHasStereo = ! $missingStereo->has(self::languageOf($default));

        if ($missingStereo->isEmpty()) {
            $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'AAC stereo', true, 'Every language has an AAC stereo track'));
        } else {
            foreach ($missingStereo as $reason) {
                $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'AAC stereo', false, $reason));
            }
        }

        if ($defaultLanguageHasStereo) {
            $checks->push(new CompatibilityCheck(
                ProblemArea::Audio,
                'Default audio',
                $default->isAacStereo(),
                $default->isAacStereo()
                    ? "Default track {$default->describe()} is AAC stereo"
                    : "The default audio track {$default->describe()} isn't AAC stereo; the AAC stereo track needs to be the default, because players start with it.",
            ));
        }

        if ($profile->audioMode === AudioMode::StereoOnly) {
            $surroundTracks = $keptStreams->filter(fn (AudioStream $stream): bool => $stream->channels > 2);

            foreach ($surroundTracks as $stream) {
                $checks->push(new CompatibilityCheck(
                    ProblemArea::Audio,
                    'Surround audio',
                    false,
                    "Audio {$stream->describe()} is surround; it will be dropped.",
                ));
            }

            $unsupportedStereo = $keptStreams
                ->filter(fn (AudioStream $stream): bool => $stream->channels <= 2)
                ->reject(fn (AudioStream $stream): bool => in_array($stream->codec, $profile->keptAudioCodecs, true))
                ->map(fn (AudioStream $stream): string => "Audio {$stream->describe()} isn't supported everywhere; it will be converted.");

            if ($unsupportedStereo->isEmpty() && $surroundTracks->isEmpty()) {
                $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'Audio codecs', true, 'All audio tracks are compatible stereo'));
            } else {
                foreach ($unsupportedStereo as $reason) {
                    $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'Audio codec', false, $reason));
                }
            }

            return $checks;
        }

        $unsupported = $keptStreams
            ->reject(fn (AudioStream $stream): bool => in_array($stream->codec, $profile->keptAudioCodecs, true))
            ->map(fn (AudioStream $stream): string => "Audio {$stream->describe()} isn't supported everywhere; it will be converted.");

        if ($unsupported->isEmpty()) {
            $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'Audio codecs', true, 'All audio tracks use supported codecs'));
        } else {
            foreach ($unsupported as $reason) {
                $checks->push(new CompatibilityCheck(ProblemArea::Audio, 'Audio codec', false, $reason));
            }
        }

        return $checks;
    }

    /**
     * @param  Collection<int, SubtitleStream>  $streams
     * @return Collection<int, CompatibilityCheck>
     */
    private function subtitles(Collection $streams, PlaybackProfile $profile): Collection
    {
        if ($streams->isEmpty()) {
            return collect([
                new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', true, 'No subtitles'),
            ]);
        }

        if ($profile->container === ContainerFormat::Mkv) {
            return collect([
                new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', true, 'All subtitles are supported in MKV'),
            ]);
        }

        $imageGroups = $streams
            ->reject(fn (SubtitleStream $stream): bool => $stream->isText())
            ->groupBy('codec');

        if ($imageGroups->isEmpty()) {
            return collect([
                new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', true, 'All subtitles are MP4-compatible text'),
            ]);
        }

        return $imageGroups
            ->map(fn (Collection $images, string $codec): CompatibilityCheck => new CompatibilityCheck(
                ProblemArea::Subtitles,
                'Subtitles',
                false,
                Str::plural('Subtitle', $images->count()).' '.$images->map(fn (SubtitleStream $stream): string => "#{$stream->index}")->join(', ', ' and ')
                    .' '.($images->count() === 1 ? 'is a ' : 'are ').MediaLabel::codec($codec).' image '.Str::plural('subtitle', $images->count())
                    .'; MP4 can\'t hold '.($images->count() === 1 ? 'it' : 'them').', so '.($images->count() === 1 ? 'it' : 'they').' will be dropped.',
            ))
            ->values();
    }

    /**
     * @param  Collection<int, SubtitleStream>  $subtitles
     * @return Collection<int, non-falsy-string>
     */
    private function notes(Collection $subtitles, PlaybackProfile $profile, bool $languageFallback, ?string $fallbackLanguage = null): Collection
    {
        $notes = collect();

        if ($languageFallback) {
            $keptLabel = $fallbackLanguage !== null
                ? 'the original audio ('.PickMainAudioTracks::languageName($fallbackLanguage).')'
                : 'the original audio';

            $notes->push(
                $profile->audioLanguageMode === AudioLanguageMode::Skip
                    ? "Removing the excluded languages would leave no audio tracks, so {$keptLabel} will be kept."
                    : "No audio tracks matched the kept languages, so {$keptLabel} will be kept.",
            );
        }

        if ($profile->container === ContainerFormat::Mp4) {
            foreach ($subtitles->filter(fn (SubtitleStream $stream): bool => in_array($stream->codec, ['ass', 'ssa'], true)) as $stream) {
                $notes->push("Subtitle #{$stream->index} is ".MediaLabel::codec($stream->codec).'; it will become plain text and lose its styling.');
            }
        }

        return $notes->values();
    }

    private static function languageScope(string $language): string
    {
        return $language === PickMainAudioTracks::UNKNOWN_LANGUAGE
            ? 'for untagged audio'
            : 'in '.PickMainAudioTracks::languageName($language);
    }

    private static function languageOf(AudioStream $stream): string
    {
        return PickMainAudioTracks::languageKey($stream->language);
    }
}

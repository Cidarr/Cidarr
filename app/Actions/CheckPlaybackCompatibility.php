<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\CompatibilityCheck;
use App\Data\CompatibilityProblem;
use App\Data\CompatibilityReport;
use App\Data\FrameSize;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Data\SubtitleStream;
use App\Data\VideoStream;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ChromaSubsampling;
use App\Enums\ContainerFormat;
use App\Enums\DynamicRange;
use App\Enums\HdrMode;
use App\Enums\ProblemArea;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;
use App\Support\LanguageCode;
use App\Support\MediaLabel;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

final readonly class CheckPlaybackCompatibility
{
    public const string FASTSTART_CHECK = 'Faststart';

    public const string H264_LEVEL_CHECK = 'H.264 level';

    public const string CLOSED_CAPTIONS_CHECK = 'Embedded captions';

    public const string HEVC_CODEC_TAG_CHECK = 'HEVC codec tag';

    public function __construct(
        private PickMainAudioTracks $pickMainAudioTracks,
        private FilterAudioTracks $filterAudioTracks = new FilterAudioTracks,
        private FilterSubtitleTracks $filterSubtitleTracks = new FilterSubtitleTracks,
    ) {}

    public function handle(MediaInfo $info, PlaybackProfile $profile): CompatibilityReport
    {
        $filteredAudio = $this->filterAudioTracks->handle($info->audioStreams, $profile);
        $mainAudioTracks = $this->pickMainAudioTracks->handleStreams($filteredAudio['kept']);
        $filteredSubtitles = $this->filterSubtitleTracks->handle($info->subtitleStreams, $profile);
        $videoChecks = $this->video($info, $info->primaryVideo(), $profile);
        $willReencodeVideo = $videoChecks->contains(
            fn (CompatibilityCheck $check): bool => ! $check->passed
                && ! in_array($check->label, [self::H264_LEVEL_CHECK, self::CLOSED_CAPTIONS_CHECK, self::HEVC_CODEC_TAG_CHECK], true),
        );
        $primaryAudio = $filteredAudio['kept']->first(fn (AudioStream $stream): bool => $stream->disposition->default)
            ?? $filteredAudio['kept']->first();
        $forcedImageToBurn = $this->filterSubtitleTracks->pickForcedImageToBurn($filteredSubtitles['kept'], $profile, $primaryAudio?->language);

        $checks = $this->container($info, $profile)
            ->concat($videoChecks)
            ->concat($this->audio($info->audioStreams, $filteredAudio['kept'], $filteredAudio['dropped'], $mainAudioTracks, $profile))
            ->concat($this->subtitles($info->subtitleStreams, $filteredSubtitles['kept'], $filteredSubtitles['dropped'], $profile, $willReencodeVideo, $forcedImageToBurn))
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
                $filteredSubtitles['kept'],
                $profile,
                $filteredAudio['languageFallback'],
                $filteredAudio['languageFallbackLanguage'],
                $willReencodeVideo,
                $forcedImageToBurn,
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
    private function video(MediaInfo $info, ?VideoStream $video, PlaybackProfile $profile): Collection
    {
        if ($video === null) {
            return collect([
                new CompatibilityCheck(ProblemArea::Video, 'Video track', false, 'There is no video track.'),
            ]);
        }

        $isH264 = $video->codec === 'h264';
        $isHevc = $video->codec === 'hevc';
        $codecPassed = match ($profile->videoCodec) {
            VideoCodec::H264 => $isH264,
            VideoCodec::H264OrHevc => $isH264 || $isHevc,
            VideoCodec::Hevc => $isHevc,
        };
        $longSide = max($video->width, $video->height);
        $shortSide = min($video->width, $video->height);
        $frameRate = $video->frameRate?->value() ?? 0.0;
        $resolutionPassed = $profile->maxLongSide === null
            || $profile->maxShortSide === null
            || ($longSide <= $profile->maxLongSide && $shortSide <= $profile->maxShortSide);
        $frameRatePassed = $profile->maxFrameRate === null
            || $frameRate <= $profile->maxFrameRate + 0.01;
        $allowsTenBit = $profile->videoCodec->allowsHevc() && ! $isH264;
        $bitDepthPassed = $allowsTenBit
            ? in_array($video->bitDepth, [8, 10], true)
            : $video->bitDepth === 8;
        $chromaPassed = $video->chromaSubsampling === ChromaSubsampling::Yuv420;
        $interlaced = $video->fieldOrder->isInterlaced() || $video->firstFrameInterlaced === true;
        $anamorphic = $video->isAnamorphic();
        $keepHdr = $profile->hdrMode === HdrMode::Keep && $profile->videoCodec->allowsHevc();
        $isRejectedDv5 = $video->dynamicRange === DynamicRange::DolbyVision
            && $video->dolbyVisionProfile === 5
            && $profile->convertDvProfile5;

        $checks = collect([
            new CompatibilityCheck(
                ProblemArea::Video,
                'Video codec',
                $codecPassed,
                $codecPassed
                    ? MediaLabel::codec($video->codec)
                    : match ($profile->videoCodec) {
                        VideoCodec::H264 => 'The video is '.MediaLabel::codec($video->codec).'; it needs to be H.264.',
                        VideoCodec::H264OrHevc => 'The video is '.MediaLabel::codec($video->codec).'; it needs to be H.264 or H.265.',
                        VideoCodec::Hevc => 'The video is '.MediaLabel::codec($video->codec).'; it needs to be H.265 (HEVC).',
                    },
            ),
        ]);

        if ($isH264 && $profile->videoCodec->allowsH264()) {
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

        if ($isHevc && $profile->videoCodec->allowsHevc()) {
            $profilePassed = in_array($video->profile, ['Main', 'Main 10'], true);
            $profileLabel = $video->profile !== null && Str::trim($video->profile) !== '' ? $video->profile : null;
            $checks->push(new CompatibilityCheck(
                ProblemArea::Video,
                'H.265 profile',
                $profilePassed,
                match (true) {
                    $profilePassed => (string) $video->profile,
                    $profileLabel !== null => "H.265 profile {$profileLabel} isn't supported everywhere; it needs to be Main or Main 10.",
                    default => 'Unknown H.265 profile; it needs to be Main or Main 10.',
                },
            ));

            $levelNumber = $video->levelNumber();

            if ($levelNumber !== null) {
                $maxLevelNumber = $profile->maxLevel / 10;
                $levelPassed = $levelNumber <= $maxLevelNumber + 0.01;
                $checks->push(new CompatibilityCheck(
                    ProblemArea::Video,
                    'H.265 level',
                    $levelPassed,
                    $levelPassed
                        ? "Level {$levelNumber}"
                        : "H.265 level {$levelNumber} is above {$maxLevelNumber}.",
                ));
            }

            if (
                $profile->container === ContainerFormat::Mp4
                && $info->isMp4()
                && $video->codecTag !== null
                && ! ($video->dynamicRange === DynamicRange::DolbyVision && (! $keepHdr || $isRejectedDv5))
            ) {
                $needsDvh1 = $keepHdr && $video->dynamicRange === DynamicRange::DolbyVision;
                $expectedTag = $needsDvh1 ? 'dvh1' : 'hvc1';

                if ($video->codecTag !== $expectedTag) {
                    $checks->push(new CompatibilityCheck(
                        ProblemArea::Video,
                        self::HEVC_CODEC_TAG_CHECK,
                        false,
                        $needsDvh1
                            ? "The MP4 Dolby Vision track uses tag '{$video->codecTag}'; it needs to be 'dvh1' for Apple TV and LG TVs."
                            : "The MP4 HEVC track uses tag '{$video->codecTag}'; it needs to be 'hvc1' for Apple and TV players.",
                    ));
                }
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
                $bitDepthPassed
                    ? "{$video->bitDepth}-bit"
                    : ($allowsTenBit
                        ? "The video is {$video->bitDepth}-bit; it needs to be 8-bit or 10-bit."
                        : "The video is {$video->bitDepth}-bit; it needs to be 8-bit."),
            ),
            new CompatibilityCheck(
                ProblemArea::Video,
                'Chroma',
                $chromaPassed,
                $chromaPassed ? '4:2:0' : "The chroma subsampling is {$video->chromaSubsampling->value}; it needs to be 4:2:0.",
            ),
            match (true) {
                $keepHdr && $isRejectedDv5 => new CompatibilityCheck(
                    ProblemArea::Video,
                    'Dynamic range',
                    false,
                    'The video is Dolby Vision Profile 5 (no HDR10 fallback); it will be tonemapped to SDR.',
                ),
                $keepHdr => new CompatibilityCheck(
                    ProblemArea::Video,
                    'Dynamic range',
                    true,
                    $video->dynamicRange === DynamicRange::DolbyVision && $video->dolbyVisionProfile !== null
                        ? "Dolby Vision (Profile {$video->dolbyVisionProfile})"
                        : ($video->dynamicRange === DynamicRange::Sdr && $video->colorPrimaries === 'bt709' ? 'SDR (BT.709)' : $video->dynamicRange->value),
                ),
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

        if ($profile->limitMaxBitrate && $profile->enforceMaxBitrate) {
            $outputSize = FrameSize::output($video, $profile);
            $maxBitrateKbps = $profile->maxBitrateFor($outputSize->width, $outputSize->height);

            if ($maxBitrateKbps !== null) {
                $videoBitRate = $this->effectiveVideoBitRate($info, $video);
                $limitBps = (int) round($maxBitrateKbps * 1000 * 1.15);

                if ($videoBitRate !== null && $videoBitRate > $limitBps) {
                    $actualKbps = Number::format($videoBitRate / 1000, maxPrecision: 0);
                    $limitKbps = Number::format($maxBitrateKbps);
                    $checks->push(new CompatibilityCheck(
                        ProblemArea::Video,
                        'Video bitrate',
                        false,
                        "The video bitrate ({$actualKbps} kb/s) is above the {$limitKbps} kb/s limit for {$outputSize->tier()}.",
                    ));
                } else {
                    $checks->push(new CompatibilityCheck(
                        ProblemArea::Video,
                        'Video bitrate',
                        true,
                        $videoBitRate !== null ? Number::format($videoBitRate / 1000, maxPrecision: 0).' kb/s' : 'Within limit',
                    ));
                }
            }
        }

        return $checks;
    }

    private function effectiveVideoBitRate(MediaInfo $info, VideoStream $video): ?int
    {
        if ($video->bitRate !== null) {
            return $video->bitRate;
        }

        if ($info->bitRate === null) {
            return null;
        }

        $audioBitRate = (int) $info->audioStreams->sum(fn (AudioStream $stream): int => $stream->bitRate ?? 0);

        return max(0, $info->bitRate - $audioBitRate);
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
                $this->appendAudioLanguageTagChecks($checks, $keptStreams, $profile);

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

            $this->appendAudioLanguageTagChecks($checks, $keptStreams, $profile);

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

            $this->appendAudioLanguageTagChecks($checks, $keptStreams->filter(fn (AudioStream $stream): bool => $stream->channels <= 2), $profile);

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

        $this->appendAudioLanguageTagChecks($checks, $keptStreams, $profile);

        return $checks;
    }

    /**
     * @param  Collection<int, CompatibilityCheck>  $checks
     * @param  Collection<int, AudioStream>  $streams
     */
    private function appendAudioLanguageTagChecks(Collection $checks, Collection $streams, PlaybackProfile $profile): void
    {
        if (! $profile->fixLanguageTags) {
            return;
        }

        foreach ($streams as $stream) {
            if ($stream->language === null) {
                continue;
            }

            $canonical = LanguageCode::normalize($stream->language) ?? 'und';

            if ($stream->language !== $canonical) {
                $checks->push(new CompatibilityCheck(
                    ProblemArea::Audio,
                    'Language tags',
                    false,
                    "Audio {$stream->describe()} uses language tag '{$stream->language}'; it will be normalized to '{$canonical}'.",
                ));
            }
        }
    }

    /**
     * @param  Collection<int, SubtitleStream>  $allStreams
     * @param  Collection<int, SubtitleStream>  $keptStreams
     * @param  Collection<int, array{stream: SubtitleStream, reason: string}>  $droppedStreams
     * @return Collection<int, CompatibilityCheck>
     */
    private function subtitles(
        Collection $allStreams,
        Collection $keptStreams,
        Collection $droppedStreams,
        PlaybackProfile $profile,
        bool $willReencodeVideo,
        ?SubtitleStream $forcedImageToBurn,
    ): Collection {
        if ($allStreams->isEmpty()) {
            return collect([
                new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', true, 'No subtitles'),
            ]);
        }

        $checks = collect();

        foreach ($droppedStreams as $dropped) {
            $checks->push(new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', false, $dropped['reason']));
        }

        if ($profile->subtitleMode === SubtitleMode::Remove) {
            return $checks;
        }

        if ($profile->subtitleMode === SubtitleMode::External) {
            foreach ($keptStreams as $stream) {
                if ($stream->isText()) {
                    $checks->push(new CompatibilityCheck(
                        ProblemArea::Subtitles,
                        'Subtitles',
                        false,
                        "Subtitle #{$stream->index} will be saved as a separate file.",
                    ));

                    continue;
                }

                $codec = MediaLabel::codec($stream->codec);

                if ($forcedImageToBurn !== null && $forcedImageToBurn->index === $stream->index && $willReencodeVideo) {
                    $checks->push(new CompatibilityCheck(
                        ProblemArea::Subtitles,
                        'Subtitles',
                        false,
                        "Subtitle #{$stream->index} is a forced {$codec} image subtitle; it will be burned into the video.",
                    ));

                    continue;
                }

                $checks->push(new CompatibilityCheck(
                    ProblemArea::Subtitles,
                    'Subtitles',
                    false,
                    "Subtitle #{$stream->index} is a {$codec} image subtitle; it can't be saved as a text file, so it will be dropped.",
                ));
            }

            return $checks->isEmpty()
                ? collect([new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', true, 'No subtitles to extract')])
                : $checks;
        }

        if ($profile->container === ContainerFormat::Mkv) {
            if ($checks->isEmpty()) {
                $checks->push(new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', true, 'All subtitles are supported in MKV'));
            }

            $this->appendSubtitleLanguageTagChecks($checks, $keptStreams, $profile);

            return $checks;
        }

        $unburnedImages = $keptStreams
            ->reject(fn (SubtitleStream $stream): bool => $stream->isText())
            ->reject(fn (SubtitleStream $stream): bool => $forcedImageToBurn !== null && $forcedImageToBurn->index === $stream->index && $willReencodeVideo);

        if ($forcedImageToBurn !== null && $willReencodeVideo) {
            $codec = MediaLabel::codec($forcedImageToBurn->codec);
            $checks->push(new CompatibilityCheck(
                ProblemArea::Subtitles,
                'Subtitles',
                false,
                "Subtitle #{$forcedImageToBurn->index} is a forced {$codec} image subtitle; MP4 can't hold it, so it will be burned into the video.",
            ));
        }

        $imageGroups = $unburnedImages->groupBy('codec');

        if ($imageGroups->isEmpty() && ($forcedImageToBurn === null || ! $willReencodeVideo) && $checks->isEmpty()) {
            $checks->push(new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', true, 'All subtitles are MP4-compatible text'));
        } else {
            foreach ($imageGroups as $codec => $images) {
                $checks->push(new CompatibilityCheck(
                    ProblemArea::Subtitles,
                    'Subtitles',
                    false,
                    Str::plural('Subtitle', $images->count()).' '.$images->map(fn (SubtitleStream $stream): string => "#{$stream->index}")->join(', ', ' and ')
                        .' '.($images->count() === 1 ? 'is a ' : 'are ').MediaLabel::codec($codec).' image '.Str::plural('subtitle', $images->count())
                        .'; MP4 can\'t hold '.($images->count() === 1 ? 'it' : 'them').', so '.($images->count() === 1 ? 'it' : 'they').' will be dropped.',
                ));
            }
        }

        $this->appendSubtitleLanguageTagChecks($checks, $keptStreams->filter(fn (SubtitleStream $stream): bool => $stream->isText()), $profile);

        return $checks->values();
    }

    /**
     * @param  Collection<int, CompatibilityCheck>  $checks
     * @param  Collection<int, SubtitleStream>  $streams
     */
    private function appendSubtitleLanguageTagChecks(Collection $checks, Collection $streams, PlaybackProfile $profile): void
    {
        if (! $profile->fixLanguageTags) {
            return;
        }

        foreach ($streams as $stream) {
            if ($stream->language === null) {
                continue;
            }

            $canonical = LanguageCode::normalize($stream->language) ?? 'und';

            if ($stream->language !== $canonical) {
                $checks->push(new CompatibilityCheck(
                    ProblemArea::Subtitles,
                    'Language tags',
                    false,
                    "Subtitle #{$stream->index} uses language tag '{$stream->language}'; it will be normalized to '{$canonical}'.",
                ));
            }
        }
    }

    /**
     * @param  Collection<int, SubtitleStream>  $keptSubtitles
     * @return Collection<int, non-falsy-string>
     */
    private function notes(
        Collection $keptSubtitles,
        PlaybackProfile $profile,
        bool $languageFallback,
        ?string $fallbackLanguage = null,
        bool $willReencodeVideo = false,
        ?SubtitleStream $forcedImageToBurn = null,
    ): Collection {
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

        if ($profile->container === ContainerFormat::Mp4 && $profile->subtitleMode === SubtitleMode::Embedded) {
            foreach ($keptSubtitles->filter(fn (SubtitleStream $stream): bool => in_array($stream->codec, ['ass', 'ssa'], true)) as $stream) {
                $notes->push("Subtitle #{$stream->index} is ".MediaLabel::codec($stream->codec).'; it will become plain text and lose its styling.');
            }
        }

        if ($forcedImageToBurn !== null && ! $willReencodeVideo) {
            $notes->push("Subtitle #{$forcedImageToBurn->index} is a forced image subtitle, but the video is being copied so it won't be burned in.");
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

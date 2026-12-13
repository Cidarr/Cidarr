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
use App\Enums\ChromaSubsampling;
use App\Enums\ProblemArea;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

final readonly class CheckPlaybackCompatibility
{
    public const string H264_LEVEL_CHECK = 'H.264 level';

    public const string CLOSED_CAPTIONS_CHECK = 'Embedded captions';

    private const array CODEC_NAMES = [
        'h264' => 'H.264',
        'hevc' => 'HEVC',
        'av1' => 'AV1',
        'vp9' => 'VP9',
        'mpeg2video' => 'MPEG-2',
        'mpeg4' => 'MPEG-4 Part 2',
        'vc1' => 'VC-1',
        'aac' => 'AAC',
        'ac3' => 'AC3',
        'eac3' => 'EAC3',
        'dts' => 'DTS',
        'truehd' => 'TrueHD',
        'flac' => 'FLAC',
        'opus' => 'Opus',
        'vorbis' => 'Vorbis',
        'mp3' => 'MP3',
        'hdmv_pgs_subtitle' => 'PGS',
        'dvd_subtitle' => 'VobSub',
        'dvb_subtitle' => 'DVB',
        'matroska' => 'Matroska',
        'avi' => 'AVI',
        'mpegts' => 'MPEG-TS',
    ];

    public function __construct(private PickMainAudioTracks $pickMainAudioTracks) {}

    public function handle(MediaInfo $info, PlaybackProfile $profile): CompatibilityReport
    {
        $mainAudioTracks = $this->pickMainAudioTracks->handle($info);
        $checks = $this->container($info)
            ->concat($this->video($info->primaryVideo(), $profile))
            ->concat($this->audio($info->audioStreams, $mainAudioTracks, $profile))
            ->concat($this->subtitles($info->subtitleStreams))
            ->values();

        $problems = $checks
            ->reject(fn (CompatibilityCheck $check): bool => $check->passed)
            ->map(fn (CompatibilityCheck $check): CompatibilityProblem => new CompatibilityProblem($check->area, $check->detail))
            ->values();

        return new CompatibilityReport(
            profile: $profile,
            problems: $problems,
            mainAudioTracks: $mainAudioTracks,
            notes: $this->notes($info->subtitleStreams),
            checks: $checks,
        );
    }

    /**
     * @return Collection<int, CompatibilityCheck>
     */
    private function container(MediaInfo $info): Collection
    {
        $isQuickTime = Str::trim((string) $info->tag('major_brand')) === 'qt';

        $checks = collect([
            match (true) {
                ! $info->isMp4() => new CompatibilityCheck(
                    ProblemArea::Container,
                    'Container',
                    false,
                    'The container is '.self::name($info->formats->first() ?? 'unknown').'; it needs to be MP4.',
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
                'Faststart',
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
        $resolutionPassed = $longSide <= $profile->maxLongSide && $shortSide <= $profile->maxShortSide;
        $frameRatePassed = $frameRate <= $profile->maxFrameRate + 0.01;
        $bitDepthPassed = $video->bitDepth === 8;
        $chromaPassed = $video->chromaSubsampling === ChromaSubsampling::Yuv420;
        $interlaced = $video->fieldOrder->isInterlaced() || $video->firstFrameInterlaced === true;
        $anamorphic = $video->isAnamorphic();

        $checks = collect([
            new CompatibilityCheck(
                ProblemArea::Video,
                'Video codec',
                $isH264,
                $isH264 ? 'H.264' : 'The video is '.self::name($video->codec).'; it needs to be H.264.',
            ),
        ]);

        if ($isH264) {
            $profilePassed = in_array($video->profile, $profile->videoProfiles, true);
            $checks->push(new CompatibilityCheck(
                ProblemArea::Video,
                'H.264 profile',
                $profilePassed,
                $profilePassed
                    ? (string) $video->profile
                    : "H.264 profile {$video->profile} isn't supported everywhere; it needs to be High, Main or Baseline.",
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
                    : 'The frame rate '.Number::format($frameRate, maxPrecision: 3).' fps is above '.Number::format($profile->maxFrameRate).' fps.',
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
     * @param  Collection<int, AudioStream>  $streams
     * @param  Collection<string, AudioStream>  $mainAudioTracks
     * @return Collection<int, CompatibilityCheck>
     */
    private function audio(Collection $streams, Collection $mainAudioTracks, PlaybackProfile $profile): Collection
    {
        if ($streams->isEmpty()) {
            return collect([
                new CompatibilityCheck(ProblemArea::Audio, 'Audio', true, 'No audio tracks'),
            ]);
        }

        $default = $streams->first(fn (AudioStream $stream): bool => $stream->disposition->default) ?? $streams->firstOrFail();
        $mainStereo = $streams->filter(fn (AudioStream $stream): bool => $stream->isAacStereo() && ! $stream->isSecondary());

        $missingStereo = $mainAudioTracks
            ->reject(fn (AudioStream $main, string $language): bool => $mainStereo->contains(
                fn (AudioStream $stream): bool => self::languageOf($stream) === $language,
            ))
            ->map(fn (AudioStream $main, string $language): string => 'There is no AAC stereo track in '.self::language($language).'; '
                .($main->channels <= 2 ? "audio {$main->describe()} will be converted to AAC." : "one will be made from {$main->describe()}."));

        $defaultLanguageHasStereo = ! $missingStereo->has(self::languageOf($default));

        $unsupported = $streams
            ->reject(fn (AudioStream $stream): bool => in_array($stream->codec, $profile->keptAudioCodecs, true))
            ->map(fn (AudioStream $stream): string => "Audio {$stream->describe()} is ".self::name($stream->codec).'; it will be converted.');

        $checks = collect();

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
    private function subtitles(Collection $streams): Collection
    {
        if ($streams->isEmpty()) {
            return collect([
                new CompatibilityCheck(ProblemArea::Subtitles, 'Subtitles', true, 'No subtitles'),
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
                    .' '.($images->count() === 1 ? 'is a ' : 'are ').self::name($codec).' image '.Str::plural('subtitle', $images->count())
                    .'; MP4 can\'t hold '.($images->count() === 1 ? 'it' : 'them').', so '.($images->count() === 1 ? 'it' : 'they').' will be dropped.',
            ))
            ->values();
    }

    /**
     * @param  Collection<int, SubtitleStream>  $subtitles
     * @return Collection<int, non-falsy-string>
     */
    private function notes(Collection $subtitles): Collection
    {
        return $subtitles
            ->filter(fn (SubtitleStream $stream): bool => in_array($stream->codec, ['ass', 'ssa'], true))
            ->map(fn (SubtitleStream $stream): string => "Subtitle #{$stream->index} is ".Str::upper($stream->codec).'; it will become plain text and lose its styling.')
            ->values();
    }

    private static function name(string $codec): string
    {
        return self::CODEC_NAMES[$codec] ?? Str::upper($codec);
    }

    private static function language(string $language): string
    {
        return $language === PickMainAudioTracks::UNKNOWN_LANGUAGE ? 'tracks without a language' : PickMainAudioTracks::languageName($language);
    }

    private static function languageOf(AudioStream $stream): string
    {
        return $stream->language ?? PickMainAudioTracks::UNKNOWN_LANGUAGE;
    }
}

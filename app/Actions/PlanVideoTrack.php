<?php

namespace App\Actions;

use App\Data\CompatibilityReport;
use App\Data\FrameSize;
use App\Data\HardwareEncoder;
use App\Data\PlannedTrack;
use App\Data\PlaybackProfile;
use App\Data\Ratio;
use App\Data\SubtitleStream;
use App\Data\VideoStream;
use App\Enums\ContainerFormat;
use App\Enums\DynamicRange;
use App\Enums\HdrMode;
use App\Enums\ProblemArea;
use App\Support\MediaLabel;
use Illuminate\Support\Number;
use InvalidArgumentException;

final class PlanVideoTrack
{
    /**
     * ITU-T H.264 Table A-1 limits (Main/Baseline MaxBR floor; High allows 1.25x).
     *
     * @var array<int, array{maxFs: int, maxMbPerSec: int, maxDpbMbs: int, maxBitRate: int, maxBuffer: int}>
     */
    private const array H264_LEVEL_LIMITS = [
        30 => ['maxFs' => 1_620, 'maxMbPerSec' => 40_500, 'maxDpbMbs' => 8_100, 'maxBitRate' => 10_000_000, 'maxBuffer' => 10_000_000],
        31 => ['maxFs' => 3_600, 'maxMbPerSec' => 108_000, 'maxDpbMbs' => 18_000, 'maxBitRate' => 14_000_000, 'maxBuffer' => 14_000_000],
        32 => ['maxFs' => 5_120, 'maxMbPerSec' => 216_000, 'maxDpbMbs' => 20_480, 'maxBitRate' => 20_000_000, 'maxBuffer' => 20_000_000],
        40 => ['maxFs' => 8_192, 'maxMbPerSec' => 245_760, 'maxDpbMbs' => 32_768, 'maxBitRate' => 20_000_000, 'maxBuffer' => 25_000_000],
        41 => ['maxFs' => 8_192, 'maxMbPerSec' => 245_760, 'maxDpbMbs' => 32_768, 'maxBitRate' => 50_000_000, 'maxBuffer' => 62_500_000],
        42 => ['maxFs' => 8_704, 'maxMbPerSec' => 522_240, 'maxDpbMbs' => 34_816, 'maxBitRate' => 50_000_000, 'maxBuffer' => 62_500_000],
        50 => ['maxFs' => 22_080, 'maxMbPerSec' => 589_824, 'maxDpbMbs' => 110_400, 'maxBitRate' => 135_000_000, 'maxBuffer' => 135_000_000],
        51 => ['maxFs' => 36_864, 'maxMbPerSec' => 983_040, 'maxDpbMbs' => 184_320, 'maxBitRate' => 240_000_000, 'maxBuffer' => 240_000_000],
        52 => ['maxFs' => 36_864, 'maxMbPerSec' => 2_073_600, 'maxDpbMbs' => 184_320, 'maxBitRate' => 240_000_000, 'maxBuffer' => 240_000_000],
    ];

    /**
     * Main tier. Levels 4.0 and 5.0 take the same picture sizes as 4.1 and 5.1, with a lower bitrate.
     *
     * @var array<int, array{maxLumaPictureSize: int, maxLumaSampleRate: int, maxBitrate: int}>
     */
    private const array HEVC_LEVEL_LIMITS = [
        30 => ['maxLumaPictureSize' => 552_960, 'maxLumaSampleRate' => 16_588_800, 'maxBitrate' => 6_000],
        31 => ['maxLumaPictureSize' => 983_040, 'maxLumaSampleRate' => 33_177_600, 'maxBitrate' => 10_000],
        41 => ['maxLumaPictureSize' => 2_228_224, 'maxLumaSampleRate' => 133_693_440, 'maxBitrate' => 20_000],
        51 => ['maxLumaPictureSize' => 8_912_896, 'maxLumaSampleRate' => 534_773_760, 'maxBitrate' => 40_000],
        52 => ['maxLumaPictureSize' => 8_912_896, 'maxLumaSampleRate' => 1_069_547_520, 'maxBitrate' => 60_000],
    ];

    private const int TARGET_BITRATE_PEAK = 31_250; // vbv_maxrate in the x264 settings of real YIFY files, which average 2,250 kb/s

    /**
     * @var array<string, float>
     */
    private const array BITRATE_COMPARED_TO_H264 = ['hevc' => 0.6, 'vp9' => 0.6, 'av1' => 0.5];

    public function willReencode(VideoStream $video, PlaybackProfile $profile, CompatibilityReport $report, bool $forceReencode = false): bool
    {
        if ($forceReencode) {
            return true;
        }

        if ($report->reasonsFor(ProblemArea::Video)->isEmpty()) {
            return false;
        }

        return $this->bitstreamFixTrack($video, $profile, $report) === null;
    }

    public function handle(VideoStream $video, PlaybackProfile $profile, CompatibilityReport $report, ?SubtitleStream $burnSubtitle = null, bool $forceReencode = false, ?int $sourceBitRate = null, ?HardwareEncoder $hardware = null, ?int $processorThreads = null): PlannedTrack
    {
        if (! $forceReencode) {
            if ($report->reasonsFor(ProblemArea::Video)->isEmpty()) {
                return $this->copyTrack($video, $profile);
            }

            if (($bitstreamFix = $this->bitstreamFixTrack($video, $profile, $report)) !== null) {
                return $bitstreamFix;
            }
        }

        $upright = FrameSize::upright($video);
        $output = FrameSize::output($video, $profile);
        $width = $output->width;
        $height = $output->height;
        $frameRate = $this->outputFrameRate($video, $profile);
        $rung = $this->ladderRung($width, $height, $profile);
        $deinterlace = $video->fieldOrder->isInterlaced() || $video->firstFrameInterlaced === true;
        $resize = $width !== $upright->width || $height !== $upright->height || $video->isAnamorphic();
        $codec = $profile->videoCodec->targetCodec();
        $preserveHdr = $this->keepsHdr($video, $profile);
        $tenBit = $preserveHdr || $codec === 'av1' || ($codec === 'hevc' && $profile->tenBit);
        $pixelFormat = $tenBit ? 'yuv420p10le' : 'yuv420p';

        $colorFilter = match (true) {
            ! $preserveHdr && $video->dynamicRange->isHdr() => "tonemapx=tonemap=bt2390:t=bt709:m=bt709:p=bt709:format={$pixelFormat}",
            default => "format={$pixelFormat}",
        };

        $hardwareFilters = fn (bool $forOverlay): string => (string) $hardware?->pictureFilters(
            size: $resize ? "w={$width}:h={$height}" : null,
            deinterlace: $deinterlace,
            squarePixels: $video->isAnamorphic(),
            frameRate: $frameRate?->toString('/'),
            tonemap: ! $preserveHdr && $video->dynamicRange->isHdr(),
            tenBit: $tenBit,
            forOverlay: $forOverlay,
        );

        $filters = $hardware?->filters !== null ? collect([$hardwareFilters(false)]) : collect([
            $deinterlace ? 'bwdif=mode=send_frame' : null,
            $resize ? "scale={$width}:{$height}".($video->isAnamorphic() ? ',setsar=1' : '') : null,
            $frameRate !== null ? "fps={$frameRate->toString('/')}" : null,
            $colorFilter,
            $burnSubtitle === null ? $hardware?->uploadFilter($tenBit) : null,
        ])->filter();

        $changes = collect([
            $deinterlace ? 'deinterlace' : null,
            $resize ? "resize to {$width}×{$height}" : null,
            $frameRate !== null ? 'reduce to '.Number::format($frameRate->value(), maxPrecision: 3).' fps' : null,
            $preserveHdr && $video->dynamicRange === DynamicRange::DolbyVision ? 'keep HDR10 base layer' : null,
            ! $preserveHdr && $video->dynamicRange->isHdr() ? "tonemap {$video->dynamicRange->value} to SDR" : null,
            $video->hasClosedCaptions && $codec === 'h264' ? 'strip embedded closed captions' : null,
            $burnSubtitle !== null ? "burn forced subtitle #{$burnSubtitle->index}" : null,
        ])->filter();

        $rungLevel = $profile->targetBitrate && $rung['level'] === 40 ? 41 : $rung['level']; // Level 4.0 allows peaks up to 25 Mb/s and Level 4.1 up to 62.5 Mb/s
        $level = $this->encodingLevel($width, $height, $frameRate ?? $video->frameRate, $rungLevel);
        $levelPeakBitrate = intdiv(self::H264_LEVEL_LIMITS[$level]['maxBitRate'] * 5, 4 * 1000); // the High profile allows 1.25 times the limits of the level
        $levelBuffer = intdiv(self::H264_LEVEL_LIMITS[$level]['maxBuffer'] * 5, 4 * 1000);
        $peakBitrate = min(max(self::TARGET_BITRATE_PEAK, $rung['maxBitrate'] * 2), $levelPeakBitrate);
        $averageBitrate = $this->averageBitrate($video, $sourceBitRate, min($rung['maxBitrate'], $peakBitrate));

        $smartQuality = "smart quality {$profile->smartQualityTarget}/100".($profile->perSceneQuality ? ' per scene' : '');
        $qualitySummary = match (true) {
            $profile->targetBitrate => 'average bitrate '.Number::format($averageBitrate).' kb/s',
            $profile->smartQuality && $profile->limitMaxBitrate => "{$smartQuality}, up to ".self::formatBitrate($rung['maxBitrate']),
            $profile->smartQuality => $smartQuality,
            $profile->limitMaxBitrate && $profile->videoCrf === 22 => 'high quality, up to '.self::formatBitrate($rung['maxBitrate']),
            $profile->limitMaxBitrate => "CRF {$profile->videoCrf}, up to ".self::formatBitrate($rung['maxBitrate']),
            default => "CRF {$profile->videoCrf}",
        };

        $burnFilters = match (true) {
            $burnSubtitle === null => null,
            $hardware?->filters !== null => ['picture' => $hardwareFilters(true), ...$hardware->burnFilters($this->subtitleFilter($burnSubtitle, $width, $height), $width, $height)],
            default => [
                'picture' => $filters->join(','),
                'subtitle' => $this->subtitleFilter($burnSubtitle, $width, $height),
                'overlay' => collect(['overlay=eof_action=pass:repeatlast=0'.($tenBit ? ':format=yuv420p10' : ''), $hardware?->uploadFilter($tenBit)])->filter()->join(','),
            ],
        };
        $filterComplex = $burnFilters !== null
            // overlay runs after scale and tonemap so SDR bitmap subtitles are sized to the output frame and never HDR-tonemapped
            ? "[0:{$video->index}]{$burnFilters['picture']}[vbase];[0:{$burnSubtitle->index}]{$burnFilters['subtitle']}[sub];[vbase][sub]{$burnFilters['overlay']}[vout]"
            : null;

        if ($codec === 'av1') {
            return $this->encodeAv1Track(
                $video,
                $profile,
                $width,
                $height,
                $rung,
                $filters->join(','),
                $filterComplex,
                $preserveHdr,
                $qualitySummary,
                $changes->all(),
                $hardware,
            );
        }

        if ($codec === 'hevc') {
            return $this->encodeHevcTrack(
                $video,
                $profile,
                $width,
                $height,
                $frameRate ?? $video->frameRate,
                $rung,
                $filters->join(','),
                $filterComplex,
                $preserveHdr,
                $tenBit,
                $qualitySummary,
                $changes->all(),
                $hardware,
                $processorThreads,
            );
        }

        $rateControl = match (true) {
            $hardware !== null && $profile->targetBitrate => $hardware->bitrateOptions($averageBitrate, $peakBitrate),
            $hardware !== null => $hardware->qualityOptions($profile->videoCrf, $profile->limitMaxBitrate ? $rung['maxBitrate'] : null),
            $profile->targetBitrate => [
                '-b:{track}', "{$averageBitrate}k",
                '-maxrate:{track}', "{$peakBitrate}k",
                '-bufsize:{track}', "{$peakBitrate}k",
            ],
            $profile->limitMaxBitrate => [
                '-crf:{track}', (string) $profile->videoCrf,
                '-maxrate:{track}', "{$rung['maxBitrate']}k", // the VBV cap keeps peaks within what weak clients and remote streams can sustain
                '-bufsize:{track}', ($rung['maxBitrate'] * 2).'k',
            ],
            default => [
                '-crf:{track}', (string) $profile->videoCrf, // constant quality: x264 spends what each scene needs, so simple or already-lean content comes out small
                '-maxrate:{track}', "{$levelPeakBitrate}k",
                '-bufsize:{track}', ($profile->perSceneQuality ? intdiv($levelPeakBitrate, 2) : $levelBuffer).'k', // every scene starts with an x264 that expects a 90% full player buffer, so joined scenes only fit in it when each one uses less
            ],
        };

        return new PlannedTrack(
            type: 'v',
            source: $video->index,
            options: [
                ...($filterComplex === null ? ['-filter:{track}', $filters->join(',')] : []),
                '-c:{track}', $hardware?->codec('h264') ?? 'libx264',
                ...($hardware?->presetOptions($profile->videoPreset) ?? ['-preset:{track}', $profile->videoPreset]),
                '-profile:{track}', 'high',
                ...($hardware?->h264LevelOptions($level) ?? ['-level:{track}', (string) ($level / 10)]),
                ...$rateControl,
                ...($video->hasClosedCaptions ? ($hardware?->withoutClosedCaptionsOptions() ?? ['-a53cc:{track}', '0']) : []), // libx264 copies A/53 closed captions by default unless disabled
            ],
            step: "Encode video #{$video->index} to H.264 {$width}×{$height}{$this->encoderLabel($hardware)} ({$qualitySummary})"
                .($changes->isEmpty() ? '' : ': '.$changes->join(', ', ' and ')).'.',
            mapSource: $filterComplex !== null ? '[vout]' : null,
            filterComplex: $filterComplex,
            filterBeforeOverlay: $filterComplex !== null ? $filters->join(',') : null,
            twoPass: $profile->targetBitrate && $hardware === null,
        );
    }

    private function subtitleFilter(SubtitleStream $subtitle, int $width, int $height): string
    {
        if ($subtitle->codec !== 'hdmv_pgs_subtitle') {
            return "scale={$width}:{$height}";
        }

        $screenWidth = (int) round($height * 16 / 9 / 2) * 2; // Blu-ray subtitles are made for a 16:9 screen, also when the black bars of the video were cropped off

        return "scale={$screenWidth}:{$height},pad=max({$width}\\,iw):{$height}:(ow-iw)/2:0:black@0,crop={$width}:{$height}";
    }

    private function encoderLabel(?HardwareEncoder $hardware): string
    {
        return $hardware === null ? '' : " with {$hardware->label()}";
    }

    private function averageBitrate(VideoStream $video, ?int $sourceBitRate, int $target): int
    {
        if (! $sourceBitRate) {
            return $target;
        }

        return max(1, min($target, (int) ($sourceBitRate / 1000 / (self::BITRATE_COMPARED_TO_H264[$video->codec] ?? 1.0))));
    }

    private function copyTrack(VideoStream $video, PlaybackProfile $profile, ?string $extraNote = null): PlannedTrack
    {
        $codec = MediaLabel::codec($video->codec);
        $options = ['-c:{track}', 'copy'];
        $needsStrictUnofficial = false;

        if ($profile->container === ContainerFormat::Mp4 && $video->codec === 'hevc') {
            $isDolbyVision = $video->dynamicRange === DynamicRange::DolbyVision && $profile->hdrMode === HdrMode::Keep;

            if ($isDolbyVision) {
                $options[] = '-tag:{track}';
                $options[] = 'dvh1'; // Apple TV and LG webOS require dvh1 for MP4 Dolby Vision; hvc1 silently strips the dvcC box
                $needsStrictUnofficial = true;
            } else {
                $options[] = '-tag:{track}';
                $options[] = 'hvc1'; // Apple devices refuse the default hev1 tag in MP4
            }
        }

        return new PlannedTrack(
            type: 'v',
            source: $video->index,
            options: $options,
            step: "Copy video #{$video->index} ({$codec} {$video->width}×{$video->height})".($extraNote !== null ? " and {$extraNote}." : ' as it is.'),
            needsStrictUnofficial: $needsStrictUnofficial,
        );
    }

    /**
     * @param  array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}  $rung
     * @param  array<int, string>  $changes
     */
    private function encodeHevcTrack(
        VideoStream $video,
        PlaybackProfile $profile,
        int $width,
        int $height,
        ?Ratio $frameRate,
        array $rung,
        string $videoFilter,
        ?string $filterComplex,
        bool $preserveHdr,
        bool $tenBit,
        string $qualitySummary,
        array $changes,
        ?HardwareEncoder $hardware,
        ?int $processorThreads,
    ): PlannedTrack {
        $x265Params = collect();

        if ($preserveHdr) {
            if ($video->dynamicRange !== DynamicRange::Hlg) {
                $x265Params->push('hdr10=1');
            }

            $x265Params->push('colorprim=bt2020', "transfer={$this->hdrTransfer($video)}", 'colormatrix=bt2020nc');
        }

        if ($profile->limitMaxBitrate) {
            $x265Params->push(
                "vbv-maxrate={$rung['maxBitrate']}",
                'vbv-bufsize='.($rung['maxBitrate'] * 2),
            );
        } elseif (($level = $this->hevcLevel($width, $height, $frameRate)) !== null) {
            $maxBitrate = self::HEVC_LEVEL_LIMITS[$level]['maxBitrate'];
            $x265Params->push(
                "level-idc={$level}",
                'high-tier=0', // x265 would otherwise label the video High tier, which many devices don't play
                "vbv-maxrate={$maxBitrate}",
                'vbv-bufsize='.($profile->perSceneQuality ? intdiv($maxBitrate, 2) : $maxBitrate), // every scene starts with an x265 that expects a 90% full player buffer, so joined scenes only fit in it when each one uses less
            );
        }

        if ($processorThreads !== null) {
            $x265Params->push("pools={$processorThreads}"); // Docker blocks the system call x265 counts threads with, and without a number it then encodes without a thread pool, about 3 times slower
        }

        $changesCollection = collect($changes);

        return new PlannedTrack(
            type: 'v',
            source: $video->index,
            options: [
                ...($filterComplex === null ? ['-filter:{track}', $videoFilter] : []),
                '-c:{track}', $hardware?->codec('hevc') ?? 'libx265',
                ...($hardware !== null ? [
                    ...$hardware->presetOptions($profile->videoPreset),
                    '-profile:{track}', $tenBit ? 'main10' : 'main',
                    ...$hardware->qualityOptions($profile->videoCrf, $profile->limitMaxBitrate ? $rung['maxBitrate'] : null),
                ] : [
                    '-preset:{track}', $profile->videoPreset,
                    '-crf:{track}', (string) $profile->videoCrf,
                    ...($x265Params->isNotEmpty() ? ['-x265-params:{track}', $x265Params->join(':')] : []),
                ]),
                ...($preserveHdr ? $this->hdrColorOptions($video) : []),
                ...($profile->container === ContainerFormat::Mp4 ? ['-tag:{track}', 'hvc1'] : []), // Apple devices refuse the default hev1 tag in MP4
            ],
            step: "Encode video #{$video->index} to H.265 {$width}×{$height}{$this->encoderLabel($hardware)} ({$qualitySummary})"
                .($changesCollection->isEmpty() ? '' : ': '.$changesCollection->join(', ', ' and ')).'.',
            mapSource: $filterComplex !== null ? '[vout]' : null,
            filterComplex: $filterComplex,
            filterBeforeOverlay: $filterComplex !== null ? $videoFilter : null,
        );
    }

    /**
     * @param  array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}  $rung
     * @param  array<int, string>  $changes
     */
    private function encodeAv1Track(
        VideoStream $video,
        PlaybackProfile $profile,
        int $width,
        int $height,
        array $rung,
        string $videoFilter,
        ?string $filterComplex,
        bool $preserveHdr,
        string $qualitySummary,
        array $changes,
        ?HardwareEncoder $hardware,
    ): PlannedTrack {
        $maxBitrate = $profile->limitMaxBitrate ? $rung['maxBitrate'] : null;
        $changesCollection = collect($changes);

        return new PlannedTrack(
            type: 'v',
            source: $video->index,
            options: [
                ...($filterComplex === null ? ['-filter:{track}', $videoFilter] : []),
                '-c:{track}', $hardware?->codec('av1') ?? 'libsvtav1',
                ...($hardware !== null ? [
                    ...$hardware->presetOptions($profile->videoPreset),
                    ...$hardware->av1ProfileOptions(),
                    ...$hardware->qualityOptions($profile->videoCrf, $maxBitrate, av1: true),
                ] : [
                    '-preset:{track}', (string) PlaybackProfile::SVT_AV1_PRESETS[$profile->videoPreset],
                    '-crf:{track}', (string) $profile->videoCrf,
                    ...($maxBitrate !== null ? [
                        '-maxrate:{track}', "{$maxBitrate}k",
                        '-bufsize:{track}', ($maxBitrate * 2).'k',
                        '-svtav1-params:{track}', 'mbr-overshoot-pct=0', // SVT-AV1 otherwise goes up to 50% over the limit
                    ] : []),
                    ...($preserveHdr ? ['-dolbyvision:{track}', '0'] : []), // ffmpeg otherwise adds the Dolby Vision metadata of the original to the video
                ]),
                ...($preserveHdr ? $this->hdrColorOptions($video) : []),
            ],
            step: "Encode video #{$video->index} to AV1 {$width}×{$height}{$this->encoderLabel($hardware)} ({$qualitySummary})"
                .($changesCollection->isEmpty() ? '' : ': '.$changesCollection->join(', ', ' and ')).'.',
            mapSource: $filterComplex !== null ? '[vout]' : null,
            filterComplex: $filterComplex,
            filterBeforeOverlay: $filterComplex !== null ? $videoFilter : null,
        );
    }

    /**
     * @return array<int, string>
     */
    private function hdrColorOptions(VideoStream $video): array
    {
        return [
            '-color_primaries:{track}', 'bt2020',
            '-color_trc:{track}', $this->hdrTransfer($video),
            '-colorspace:{track}', 'bt2020nc',
        ];
    }

    private function hdrTransfer(VideoStream $video): string
    {
        return $video->dynamicRange === DynamicRange::Hlg ? 'arib-std-b67' : 'smpte2084';
    }

    public function keepsHdr(VideoStream $video, PlaybackProfile $profile): bool
    {
        return $profile->videoCodec->allowsHdr()
            && $profile->hdrMode === HdrMode::Keep
            && $video->dynamicRange->isHdr()
            && ! ($video->dynamicRange === DynamicRange::DolbyVision && $video->dolbyVisionProfile === 5);
    }

    public function outputFrameRate(VideoStream $video, PlaybackProfile $profile): ?Ratio
    {
        $frameRate = $video->frameRate;

        if ($profile->maxFrameRate === null || $frameRate === null || $frameRate->value() <= $profile->maxFrameRate + 0.01) {
            return null;
        }

        return new Ratio($frameRate->numerator, $frameRate->denominator * (int) ceil($frameRate->value() / ($profile->maxFrameRate + 0.01)))->simplified();
    }

    private function hevcLevel(int $width, int $height, ?Ratio $frameRate): ?int
    {
        $pictureSize = $width * $height;
        $sampleRate = $pictureSize * ($frameRate?->value() ?? 0.0);

        return collect(self::HEVC_LEVEL_LIMITS)
            ->filter(fn (array $limits): bool => $pictureSize <= $limits['maxLumaPictureSize'] && $sampleRate <= $limits['maxLumaSampleRate'])
            ->keys()
            ->first();
    }

    private function encodingLevel(int $width, int $height, ?Ratio $frameRate, int $rungLevel): int
    {
        $macroblocks = intdiv($width + 15, 16) * intdiv($height + 15, 16);
        $fps = $frameRate?->value() ?? 0.0;
        $macroblocksPerSecond = $macroblocks * $fps;

        foreach (self::H264_LEVEL_LIMITS as $level => $limits) {
            if ($level < $rungLevel) {
                continue;
            }

            if ($macroblocks <= $limits['maxFs'] && $macroblocksPerSecond <= $limits['maxMbPerSec']) {
                return $level;
            }
        }

        return max($rungLevel, 52);
    }

    /**
     * @return array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}
     */
    private function ladderRung(int $width, int $height, PlaybackProfile $profile): array
    {
        $rungs = collect($profile->bitrateLadder);

        return $rungs->first(fn (array $rung): bool => max($width, $height) > max($rung['aboveWidth'], $rung['aboveHeight'])
            || min($width, $height) > min($rung['aboveWidth'], $rung['aboveHeight']))
            ?? $rungs->last() ?? throw new InvalidArgumentException("The {$profile->name} profile has no bitrate ladder.");
    }

    private function bitstreamFixTrack(VideoStream $video, PlaybackProfile $profile, CompatibilityReport $report): ?PlannedTrack
    {
        $failed = $report->failedVideoChecks();

        if ($failed->isEmpty()) {
            return null;
        }

        if ($video->codec === 'hevc' && $failed->all() === [CheckPlaybackCompatibility::HEVC_CODEC_TAG_CHECK]) {
            $tag = $video->dynamicRange === DynamicRange::DolbyVision && $profile->hdrMode === HdrMode::Keep ? 'dvh1' : 'hvc1';

            return $this->copyTrack($video, $profile, "rewrite MP4 codec tag to {$tag}");
        }

        if ($video->codec !== 'h264') {
            return null;
        }

        $filters = collect();
        $fixes = collect();

        foreach ($failed as $label) {
            if ($label === CheckPlaybackCompatibility::H264_LEVEL_CHECK) {
                if (! $this->canRewriteLevel($video, $profile)) {
                    return null;
                }

                $targetLevel = (string) ($profile->maxLevel / 10);
                $filters->push("h264_metadata=level={$targetLevel}"); // patches the SPS level header without re-encoding
                $fixes->push("rewrite H.264 level from {$video->levelNumber()} to {$targetLevel}");

                continue;
            }

            if ($label === CheckPlaybackCompatibility::CLOSED_CAPTIONS_CHECK) {
                $filters->push('filter_units=remove_types=6'); // H.264 SEI NAL unit type 6 carries A/53 closed captions
                $fixes->push('strip embedded closed captions');

                continue;
            }

            return null;
        }

        $summary = $fixes->count() === 1
            ? " and {$fixes->first()}"
            : ', '.$fixes->join(', ', ' and ');

        $codec = MediaLabel::codec($video->codec);

        return new PlannedTrack(
            type: 'v',
            source: $video->index,
            options: [
                '-c:{track}', 'copy',
                '-bsf:{track}', $filters->join(','),
            ],
            step: "Copy video #{$video->index} ({$codec} {$video->width}×{$video->height}){$summary}.",
        );
    }

    private function canRewriteLevel(VideoStream $video, PlaybackProfile $profile): bool
    {
        $limits = self::H264_LEVEL_LIMITS[$profile->maxLevel] ?? null;

        if ($limits === null || $video->level === null || $video->width <= 0 || $video->height <= 0) {
            return false;
        }

        $frameRate = $video->frameRate?->value();

        if ($frameRate === null || $frameRate <= 0.0) {
            return false;
        }

        $macroblocks = intdiv($video->width + 15, 16) * intdiv($video->height + 15, 16);

        if ($macroblocks > $limits['maxFs'] || $macroblocks * $frameRate > $limits['maxMbPerSec']) {
            return false;
        }

        $maxReferenceFrames = min(16, intdiv($limits['maxDpbMbs'], $macroblocks));

        if ($video->referenceFrames === null || $video->referenceFrames < 1 || $video->referenceFrames > $maxReferenceFrames) {
            return false;
        }

        return $video->bitRate === null || $video->bitRate <= $limits['maxBitRate'];
    }

    private static function formatBitrate(int $kbps): string
    {
        if ($kbps >= 1000) {
            return Number::format($kbps / 1000, maxPrecision: 1).' Mb/s';
        }

        return Number::format($kbps).' kb/s';
    }
}

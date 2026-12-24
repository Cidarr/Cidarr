<?php

namespace App\Actions;

use App\Data\CompatibilityReport;
use App\Data\PlannedTrack;
use App\Data\PlaybackProfile;
use App\Data\Ratio;
use App\Data\SubtitleStream;
use App\Data\VideoStream;
use App\Enums\ProblemArea;
use App\Support\MediaLabel;
use Illuminate\Support\Number;
use InvalidArgumentException;

final class PlanVideoTrack
{
    /**
     * ITU-T H.264 Table A-1 limits (Main/Baseline MaxBR floor; High allows 1.25x).
     *
     * @var array<int, array{maxFs: int, maxMbPerSec: int, maxDpbMbs: int, maxBitRate: int}>
     */
    private const array H264_LEVEL_LIMITS = [
        30 => ['maxFs' => 1_620, 'maxMbPerSec' => 40_500, 'maxDpbMbs' => 8_100, 'maxBitRate' => 10_000_000],
        31 => ['maxFs' => 3_600, 'maxMbPerSec' => 108_000, 'maxDpbMbs' => 18_000, 'maxBitRate' => 14_000_000],
        32 => ['maxFs' => 5_120, 'maxMbPerSec' => 216_000, 'maxDpbMbs' => 20_480, 'maxBitRate' => 20_000_000],
        40 => ['maxFs' => 8_192, 'maxMbPerSec' => 245_760, 'maxDpbMbs' => 32_768, 'maxBitRate' => 20_000_000],
        41 => ['maxFs' => 8_192, 'maxMbPerSec' => 245_760, 'maxDpbMbs' => 32_768, 'maxBitRate' => 50_000_000],
        42 => ['maxFs' => 8_704, 'maxMbPerSec' => 522_240, 'maxDpbMbs' => 34_816, 'maxBitRate' => 50_000_000],
        50 => ['maxFs' => 22_080, 'maxMbPerSec' => 589_824, 'maxDpbMbs' => 110_400, 'maxBitRate' => 135_000_000],
        51 => ['maxFs' => 36_864, 'maxMbPerSec' => 983_040, 'maxDpbMbs' => 184_320, 'maxBitRate' => 240_000_000],
        52 => ['maxFs' => 36_864, 'maxMbPerSec' => 2_073_600, 'maxDpbMbs' => 184_320, 'maxBitRate' => 240_000_000],
    ];

    public function willReencode(VideoStream $video, PlaybackProfile $profile, CompatibilityReport $report): bool
    {
        if ($report->reasonsFor(ProblemArea::Video)->isEmpty()) {
            return false;
        }

        return $this->bitstreamFixTrack($video, $profile, $report) === null;
    }

    public function handle(VideoStream $video, PlaybackProfile $profile, CompatibilityReport $report, ?SubtitleStream $burnSubtitle = null): PlannedTrack
    {
        if ($report->reasonsFor(ProblemArea::Video)->isEmpty()) {
            $codec = MediaLabel::codec($video->codec);

            return new PlannedTrack(
                type: 'v',
                source: $video->index,
                options: ['-c:{track}', 'copy'],
                step: "Copy video #{$video->index} ({$codec} {$video->width}×{$video->height}) as it is.",
            );
        }

        if (($bitstreamFix = $this->bitstreamFixTrack($video, $profile, $report)) !== null) {
            return $bitstreamFix;
        }

        [$uprightWidth, $uprightHeight] = $this->uprightSize($video);
        [$width, $height] = $this->outputSize($uprightWidth, $uprightHeight, $profile);
        $frameRate = $this->outputFrameRate($video, $profile);
        $rung = $this->ladderRung($width, $height, $profile);
        $level = $this->encodingLevel($width, $height, $frameRate ?? $video->frameRate, $rung['level']);
        $deinterlace = $video->fieldOrder->isInterlaced() || $video->firstFrameInterlaced === true;
        $resize = $width !== $uprightWidth || $height !== $uprightHeight || $video->isAnamorphic();

        $filters = collect([
            $deinterlace ? 'bwdif=mode=send_frame' : null,
            $resize ? "scale={$width}:{$height}".($video->isAnamorphic() ? ',setsar=1' : '') : null,
            $frameRate !== null ? "fps={$frameRate->toString('/')}" : null,
            $video->dynamicRange->isHdr() ? 'tonemapx=tonemap=bt2390:t=bt709:m=bt709:p=bt709:format=yuv420p' : 'format=yuv420p',
        ])->filter();

        $changes = collect([
            $deinterlace ? 'deinterlace' : null,
            $resize ? "resize to {$width}×{$height}" : null,
            $frameRate !== null ? 'reduce to '.Number::format($frameRate->value(), maxPrecision: 3).' fps' : null,
            $video->dynamicRange->isHdr() ? "tonemap {$video->dynamicRange->value} to SDR" : null,
            $video->hasClosedCaptions ? 'strip embedded closed captions' : null,
            $burnSubtitle !== null ? "burn forced subtitle #{$burnSubtitle->index}" : null,
        ])->filter();

        $bitrateOptions = $profile->limitMaxBitrate
            ? [
                '-maxrate:{track}', "{$rung['maxBitrate']}k", // the VBV cap keeps peaks within what weak clients and remote streams can sustain
                '-bufsize:{track}', ($rung['maxBitrate'] * 2).'k',
            ]
            : [];

        $qualitySummary = match (true) {
            $profile->limitMaxBitrate && $profile->videoCrf === 22 => 'high quality, up to '.self::formatBitrate($rung['maxBitrate']),
            $profile->limitMaxBitrate => "CRF {$profile->videoCrf}, up to ".self::formatBitrate($rung['maxBitrate']),
            default => "CRF {$profile->videoCrf}",
        };

        $filterComplex = $burnSubtitle !== null
            // overlay runs after scale and tonemap so SDR bitmap subtitles are sized to the output frame and never HDR-tonemapped
            ? "[0:{$video->index}]{$filters->join(',')}[vbase];[0:{$burnSubtitle->index}]scale={$width}:{$height}[sub];[vbase][sub]overlay=eof_action=pass:repeatlast=0[vout]"
            : null;

        return new PlannedTrack(
            type: 'v',
            source: $video->index,
            options: [
                ...($filterComplex === null ? ['-filter:{track}', $filters->join(',')] : []),
                '-c:{track}', 'libx264',
                '-preset:{track}', $profile->videoPreset,
                '-profile:{track}', 'high',
                '-level:{track}', (string) ($level / 10),
                '-crf:{track}', (string) $profile->videoCrf, // constant quality: x264 spends what each scene needs, so simple or already-lean content comes out small
                ...$bitrateOptions,
                ...($video->hasClosedCaptions ? ['-a53cc:{track}', '0'] : []), // libx264 copies A/53 closed captions by default unless disabled
            ],
            step: "Encode video #{$video->index} to H.264 {$width}×{$height} ({$qualitySummary})"
                .($changes->isEmpty() ? '' : ': '.$changes->join(', ', ' and ')).'.',
            mapSource: $filterComplex !== null ? '[vout]' : null,
            filterComplex: $filterComplex,
        );
    }

    /**
     * @return array{int, int}
     */
    private function uprightSize(VideoStream $video): array
    {
        $width = $video->isAnamorphic() ? self::even($video->width * ($video->sampleAspectRatio?->value() ?? 1)) : $video->width;

        return in_array($video->rotation, [90, 270], true) ? [$video->height, $width] : [$width, $video->height];
    }

    /**
     * @return array{int, int}
     */
    private function outputSize(int $width, int $height, PlaybackProfile $profile): array
    {
        if ($profile->maxLongSide === null || $profile->maxShortSide === null) {
            return [self::even($width), self::even($height)];
        }

        $landscape = $width >= $height;
        $scale = min(
            1,
            ($landscape ? $profile->maxLongSide : $profile->maxShortSide) / $width,
            ($landscape ? $profile->maxShortSide : $profile->maxLongSide) / $height,
        );

        return [self::even($width * $scale), self::even($height * $scale)];
    }

    public function outputFrameRate(VideoStream $video, PlaybackProfile $profile): ?Ratio
    {
        $frameRate = $video->frameRate;

        if ($profile->maxFrameRate === null || $frameRate === null || $frameRate->value() <= $profile->maxFrameRate + 0.01) {
            return null;
        }

        return new Ratio($frameRate->numerator, $frameRate->denominator * (int) ceil($frameRate->value() / ($profile->maxFrameRate + 0.01)))->simplified();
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

        if ($video->codec !== 'h264' || $failed->isEmpty()) {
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

    private static function even(float $value): int
    {
        return max(2, (int) round($value / 2) * 2);
    }

    private static function formatBitrate(int $kbps): string
    {
        if ($kbps >= 1000) {
            return Number::format($kbps / 1000, maxPrecision: 1).' Mb/s';
        }

        return Number::format($kbps).' kb/s';
    }
}

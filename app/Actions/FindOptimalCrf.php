<?php

namespace App\Actions;

use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Data\SmartQualityResult;
use App\Data\VideoStream;
use App\Exceptions\InvalidFfprobeOutput;
use App\Exceptions\ProbeFailed;
use App\Support\ConversionControl;
use App\Support\PausableProcess;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final class FindOptimalCrf
{
    private const int MIN_CRF = 16;

    private const int MAX_CRF = 30;

    private const int DEFAULT_MIN_DURATION_SECONDS = 60;

    private const int DEFAULT_SAMPLE_COUNT = 5;

    private const int DEFAULT_SAMPLE_DURATION_SECONDS = 6;

    private const int MAX_PASSES = 4;

    private const int STEP_TIMEOUT_SECONDS = 300;

    private const float HIGH_FRAME_RATE = 50.0;

    private const int VMAF_THREADS = 4;

    public function __construct(private readonly AnalyseMediaFile $analyseMediaFile) {}

    /**
     * @param  (Closure(string): void)|null  $onProgress
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    public function handle(
        MediaInfo $source,
        PlaybackProfile $profile,
        FfmpegCommand $command,
        string $workingDirectory,
        int $sampleCount = self::DEFAULT_SAMPLE_COUNT,
        int $sampleDuration = self::DEFAULT_SAMPLE_DURATION_SECONDS,
        int $minDuration = self::DEFAULT_MIN_DURATION_SECONDS,
        ?Closure $onProgress = null,
        ?Closure $onStart = null,
        ?ConversionControl $control = null,
    ): SmartQualityResult {
        if (
            ! $profile->smartQuality
            || $command->input === null
            || ! $command->reencodesVideo()
            || $source->duration === null
            || $source->duration < $minDuration
        ) {
            return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
        }

        $video = $source->primaryVideo();

        if ($video === null) {
            return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
        }

        $offsets = self::sampleOffsets($source->duration, $sampleCount, $sampleDuration);

        if ($offsets === []) {
            return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
        }

        $token = Str::uuid()->toString();
        $directory = Str::rtrim($workingDirectory, '/');
        $refPath = "{$directory}/.cidarr-sample-{$token}-ref.mkv";
        $encPath = "{$directory}/.cidarr-sample-{$token}-enc.mkv";

        try {
            $sampleTotal = count($offsets);
            $this->reportProgress($onProgress, "Extracting {$sampleTotal} reference ".Str::plural('sample', $sampleTotal).'…');

            if (! $this->extractReferenceClip($command, $video->index, $offsets, $sampleDuration, $refPath, $onStart, $control)) {
                return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
            }

            $reference = $this->probeReferenceClip($refPath);

            if ($reference === null) {
                return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
            }

            $vmafFilter = self::vmafFilter($reference);
            $low = self::MIN_CRF;
            $high = self::MAX_CRF;
            $bestCrf = null;
            $bestScore = null;
            $lowestCrfTried = null;
            $lowestCrfScore = null;
            $pass = 0;

            while ($low <= $high) {
                $pass++;
                $mid = intdiv($low + $high, 2);

                $this->reportProgress($onProgress, "Testing CRF {$mid} (pass {$pass} of ".self::MAX_PASSES.')…');

                if (! $this->encodeSample($refPath, $encPath, $command, $profile, $mid, $onStart, $control)) {
                    return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
                }

                $this->reportProgress($onProgress, "Measuring quality for CRF {$mid} (pass {$pass} of ".self::MAX_PASSES.')…');

                $score = $this->measureVmaf($encPath, $refPath, $vmafFilter, $onStart, $control);

                if ($score === null) {
                    return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
                }

                if ($lowestCrfTried === null || $mid < $lowestCrfTried) {
                    $lowestCrfTried = $mid;
                    $lowestCrfScore = $score;
                }

                if ($score >= $profile->smartQualityTarget) {
                    $bestCrf = $mid;
                    $bestScore = $score;
                    $low = $mid + 1;
                } else {
                    $high = $mid - 1;
                }
            }

            if ($bestCrf !== null && $bestScore !== null) {
                return new SmartQualityResult($bestCrf, round($bestScore, 2), count($offsets));
            }

            return new SmartQualityResult($lowestCrfTried, round($lowestCrfScore, 2), count($offsets));
        } finally {
            File::delete([$refPath, $encPath]);
        }
    }

    /**
     * @return array<int, float>
     */
    public static function sampleOffsets(float $duration, int $sampleCount = self::DEFAULT_SAMPLE_COUNT, int $sampleDuration = self::DEFAULT_SAMPLE_DURATION_SECONDS): array
    {
        if ($duration < $sampleDuration) {
            return [];
        }

        if ($sampleCount <= 1) {
            return [round(max(0.0, ($duration - $sampleDuration) / 2), 2)];
        }

        $start = $duration * 0.15;
        $end = max($start, min($duration * 0.85, $duration - $sampleDuration));
        $step = ($end - $start) / ($sampleCount - 1);

        return collect(range(0, $sampleCount - 1))
            ->map(fn (int $index): float => round($start + ($step * $index), 2))
            ->all();
    }

    public static function vmafFilter(VideoStream $reference, string $referenceInput = '1:v', string $referenceFilter = '', int $threads = self::VMAF_THREADS): string
    {
        $longSide = max($reference->width, $reference->height);
        $shortSide = min($reference->width, $reference->height);
        $isUhd = $longSide > 2560 || $shortSide > 1440;
        $isHighFrameRate = ($reference->frameRate?->value() ?? 0.0) >= self::HIGH_FRAME_RATE;

        $model = 'vmaf_v1.0.16_'.($isHighFrameRate ? 'hfr_' : '').($isUhd ? '1d5h_2160' : '3d0h');

        [$modelLongSide, $modelShortSide] = $isUhd ? [3840, 2160] : [1920, 1080];
        $size = $reference->width >= $reference->height ? "{$modelLongSide}:{$modelShortSide}" : "{$modelShortSide}:{$modelLongSide}";

        // The models score a picture that fills a 1080p or 4K screen, so smaller video is scaled up the way a player would show it
        $scale = $longSide < $modelLongSide * 0.9 && $shortSide < $modelShortSide * 0.9
            ? "scale={$size}:force_original_aspect_ratio=decrease:force_divisible_by=2:flags=bicubic,"
            : '';

        // Netflix advises measuring at 10-bit, also for 8-bit video, because VMAF v1 then detects banding better:
        // https://github.com/Netflix/vmaf/blob/v3.2.1/resource/doc/models_v1.md
        $prepare = "format=yuv420p10le,{$scale}settb=AVTB,setpts=PTS-STARTPTS";

        // libvmaf takes the encoded video first and the reference second. It uses one thread unless n_threads is set.
        return "[0:v]{$prepare}[encoded];[{$referenceInput}]{$referenceFilter}{$prepare}[reference];"
            ."[encoded][reference]libvmaf=model=version={$model}:n_threads={$threads}:ts_sync_mode=nearest";
    }

    /**
     * @param  array<int, float>  $offsets
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function extractReferenceClip(FfmpegCommand $command, int $videoIndex, array $offsets, int $sampleDuration, string $refPath, ?Closure $onStart, ?ConversionControl $control): bool
    {
        $videoFilter = $this->extractVideoFilter($command);
        $args = [
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-y',
        ];

        foreach ($offsets as $offset) {
            $args = [
                ...$args,
                '-ss', (string) $offset,
                '-t', (string) $sampleDuration,
                '-i', (string) $command->input,
            ];
        }

        $chains = [];
        $concatInputs = '';

        foreach (array_keys($offsets) as $i) {
            $filterStep = $videoFilter !== null ? "{$videoFilter}," : '';
            $chains[] = "[{$i}:{$videoIndex}]{$filterStep}setpts=PTS-STARTPTS[v{$i}]";
            $concatInputs .= "[v{$i}]";
        }

        $filterComplex = collect($chains)->implode(';').";{$concatInputs}concat=n=".count($offsets).':v=1:a=0[ref]';

        $args = [
            ...$args,
            '-filter_complex', $filterComplex,
            '-map', '[ref]',
            '-an',
            '-sn',
            '-c:v', 'ffv1', // lossless codec supporting both 8-bit yuv420p and 10-bit yuv420p10le filtered reference frames
            '-level', '3',
            '-f', 'matroska',
            $refPath,
        ];

        return $this->runStep($args, $onStart, $control)->successful();
    }

    /**
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function encodeSample(string $refPath, string $encPath, FfmpegCommand $command, PlaybackProfile $profile, int $crf, ?Closure $onStart, ?ConversionControl $control): bool
    {
        $encoder = $command->optionValue('-c:v:0') ?? $profile->videoCodec->encoder();
        $args = [
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-y',
            '-i', $refPath,
            '-an',
            '-sn',
            '-c:v', $encoder,
            '-preset', $profile->videoPreset,
            '-crf', (string) $crf,
        ];

        foreach (['-profile:v:0' => '-profile:v', '-level:v:0' => '-level:v', '-maxrate:v:0' => '-maxrate', '-bufsize:v:0' => '-bufsize', '-x265-params:v:0' => '-x265-params'] as $from => $to) {
            $value = $command->optionValue($from);

            if ($value !== null) {
                $args[] = $to;
                $args[] = $value;
            }
        }

        $args[] = '-f';
        $args[] = 'matroska';
        $args[] = $encPath;

        return $this->runStep($args, $onStart, $control)->successful();
    }

    private function probeReferenceClip(string $refPath): ?VideoStream
    {
        try {
            return $this->analyseMediaFile->handle($refPath)->primaryVideo();
        } catch (ProbeFailed|InvalidFfprobeOutput) {
            return null;
        }
    }

    /**
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function measureVmaf(string $encPath, string $refPath, string $vmafFilter, ?Closure $onStart, ?ConversionControl $control): ?float
    {
        $result = $this->runStep([
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-nostdin',
            '-i', $encPath,
            '-i', $refPath,
            '-lavfi', $vmafFilter,
            '-f', 'null',
            '-',
        ], $onStart, $control);

        $score = Str::match('/VMAF score: ([0-9.]+)/', $result->errorOutput());

        return $result->successful() && $score !== '' ? (float) $score : null;
    }

    /**
     * @param  array<int, string>  $args
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function runStep(array $args, ?Closure $onStart, ?ConversionControl $control): ProcessResult
    {
        $process = new PausableProcess(Process::forever()->start($args), $control);

        if ($onStart !== null) {
            $onStart($process->stop(...));
        }

        return $process->wait(self::STEP_TIMEOUT_SECONDS);
    }

    /**
     * @param  (Closure(string): void)|null  $onProgress
     */
    private function reportProgress(?Closure $onProgress, string $detail): void
    {
        if ($onProgress !== null) {
            $onProgress($detail);
        }
    }

    private function extractVideoFilter(FfmpegCommand $command): ?string
    {
        $filter = $command->optionValue('-filter:v:0');

        if ($filter !== null) {
            return $filter;
        }

        $filterComplex = $command->optionValue('-filter_complex');

        if ($filterComplex === null) {
            return null;
        }

        $extracted = Str::match('/^\[0:\d+\]([^\[]+)\[vbase\]/', $filterComplex);

        return $extracted !== '' ? $extracted : null;
    }
}

<?php

namespace App\Actions;

use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Data\SmartQualityResult;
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

                $score = $this->measureXpsnr($encPath, $refPath, $onStart, $control);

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

    public static function parseXpsnr(string $stderr): ?float
    {
        $lastLine = Str::of($stderr)
            ->explode("\n")
            ->filter(fn (string $line): bool => Str::contains($line, 'XPSNR'))
            ->last();

        if (! is_string($lastLine)) {
            return null;
        }

        $values = collect(['y', 'u', 'v'])->map(function (string $plane) use ($lastLine): ?float {
            $raw = Str::match("/{$plane}:\s*([0-9.]+|inf)/i", $lastLine);

            if ($raw === '') {
                return null;
            }

            return Str::lower($raw) === 'inf' ? 60.0 : (float) $raw;
        });

        if ($values->contains(null)) {
            return null;
        }

        /** @var float $y */
        $y = $values[0];
        /** @var float $u */
        $u = $values[1];
        /** @var float $v */
        $v = $values[2];

        return round((4 * $y + $u + $v) / 6, 4);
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

    /**
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function measureXpsnr(string $encPath, string $refPath, ?Closure $onStart, ?ConversionControl $control): ?float
    {
        $result = $this->runStep([
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-nostdin',
            '-i', $encPath,
            '-i', $refPath,
            '-lavfi', 'xpsnr',
            '-f', 'null',
            '-',
        ], $onStart, $control);

        if ($result->failed()) {
            return null;
        }

        return self::parseXpsnr($result->errorOutput());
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

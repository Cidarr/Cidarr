<?php

namespace App\Actions;

use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Data\SmartQualityResult;
use App\Data\VideoStream;
use App\Exceptions\FfmpegFailed;
use App\Exceptions\InvalidFfprobeOutput;
use App\Exceptions\ProbeFailed;
use App\Support\ConversionControl;
use App\Support\PausableProcess;
use App\Support\VmafMeasurement;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Throwable;

final class FindOptimalCrf
{
    public const int MIN_CRF = 16;

    public const int MIN_HARDWARE_CRF = 10;

    public const int MAX_CRF = 30;

    public const int MAX_AV1_CRF = 40;

    private const int DEFAULT_MIN_DURATION_SECONDS = 60;

    private const int DEFAULT_SAMPLE_COUNT = 5;

    private const int DEFAULT_SAMPLE_DURATION_SECONDS = 6;

    private const int STEP_TIMEOUT_SECONDS = 300;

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
        ) {
            return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
        }

        if ($source->duration === null || $source->duration < $minDuration) {
            Log::debug("{$source->fileName} is too short for Smart Quality, or its duration is unknown. Using the profile's CRF {$profile->videoCrf}.");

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

            $extraction = $this->extractReferenceClip($command, $video->index, $offsets, $sampleDuration, $refPath, $onStart, $control);

            if ($extraction->failed()) {
                return $this->useProfileCrf($source, $profile, 'taking samples failed: '.$this->reason($extraction));
            }

            $reference = $this->probeReferenceClip($refPath);

            if ($reference === null) {
                return $this->useProfileCrf($source, $profile, 'the samples could not be read.');
            }

            $low = $profile->smartQualityMinCrf ?? ($command->hardware === null ? self::MIN_CRF : self::MIN_HARDWARE_CRF);
            $high = $profile->smartQualityMaxCrf ?? ($command->encodesAv1() ? self::MAX_AV1_CRF : self::MAX_CRF);
            $maxPasses = (int) ceil(log($high - $low + 2, 2));
            $bestCrf = null;
            $bestScore = null;
            $lowestCrfTried = null;
            $lowestCrfScore = null;
            $pass = 0;

            while ($low <= $high) {
                $pass++;
                $mid = intdiv($low + $high, 2);

                $this->reportProgress($onProgress, "Testing CRF {$mid} (pass {$pass} of {$maxPasses})…");

                $encode = $this->encodeSample($refPath, $encPath, $command, $mid, $onStart, $control);

                if ($encode->failed()) {
                    return $this->useProfileCrf($source, $profile, "encoding the samples with CRF {$mid} failed: ".$this->reason($encode));
                }

                $this->reportProgress($onProgress, "Measuring quality for CRF {$mid} (pass {$pass} of {$maxPasses})…");

                $measurement = new VmafMeasurement($reference, self::VMAF_THREADS);

                try {
                    $result = $this->runStep($measurement->command(['-i', $encPath], ['-i', $refPath]), $onStart, $control);
                    $score = rescue(fn (): float => $measurement->score($result), fn (Throwable $exception): string => $exception->getMessage(), report: false);
                } finally {
                    $measurement->deleteLog();
                }

                if (is_string($score)) {
                    return $this->useProfileCrf($source, $profile, "CRF {$mid} could not be scored: {$score}");
                }

                Log::debug("Smart Quality tested CRF {$mid}: VMAF ".Number::format($score, precision: 1).", the target is {$profile->smartQualityTarget}.");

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

            $crf = $bestCrf ?? $lowestCrfTried;
            $score = $bestScore ?? $lowestCrfScore;

            if ($crf === null || $score === null) {
                return $this->useProfileCrf($source, $profile, "there is no CRF to test between {$low} and {$high}.");
            }

            return new SmartQualityResult($crf, round($score, 2), count($offsets));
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

    /**
     * @param  array<int, float>  $offsets
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function extractReferenceClip(FfmpegCommand $command, int $videoIndex, array $offsets, int $sampleDuration, string $refPath, ?Closure $onStart, ?ConversionControl $control): ProcessResult
    {
        $videoFilter = $command->referenceFilter();
        $args = [
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-y',
            ...($command->hardware?->filters !== null ? $command->hardware->deviceArguments() : []),
        ];

        foreach ($offsets as $offset) {
            $args = [
                ...$args,
                '-ss', (string) $offset,
                '-t', (string) $sampleDuration,
                ...($command->hardware?->filters !== null ? $command->hardware->decodeArguments() : []),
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

        $result = $this->runStep($args, $onStart, $control);

        if ($result->failed() && $command->hardware?->filters !== null) {
            $this->failOnHardware($result);
        }

        return $result;
    }

    /**
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function encodeSample(string $refPath, string $encPath, FfmpegCommand $command, int $crf, ?Closure $onStart, ?ConversionControl $control): ProcessResult
    {
        $hardware = $command->hardware?->withoutFilters();
        $result = $this->runStep([
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-y',
            ...($hardware?->deviceArguments() ?? []),
            '-i', $refPath,
            '-map', '0:v:0',
            ...($hardware !== null ? ['-filter:v:0', $hardware->uploadFilter($command->encodesTenBit())] : []),
            ...$command->videoEncoderOptions(),
            Str::before($command->qualityOption() ?? '-crf', ':'), $command->qualityValue($crf),
            '-f', 'matroska',
            $encPath,
        ], $onStart, $control);

        if ($result->failed() && $command->hardware !== null) {
            $this->failOnHardware($result);
        }

        return $result;
    }

    private function failOnHardware(ProcessResult $result): never
    {
        throw new FfmpegFailed($this->reason($result));
    }

    private function reason(ProcessResult $result): string
    {
        return Str::limit(RunFfmpeg::errorsFrom($result), 500) ?: "ffmpeg exited with code {$result->exitCode()}.";
    }

    private function useProfileCrf(MediaInfo $source, PlaybackProfile $profile, string $reason): SmartQualityResult
    {
        Log::warning("Smart Quality could not test {$source->fileName}, so it is converted with the profile's CRF {$profile->videoCrf}: {$reason}");

        return new SmartQualityResult($profile->videoCrf, null, 0, usedFallback: true);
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
}

<?php

namespace App\Actions;

use App\Data\ConversionProgress;
use App\Data\FfmpegCommand;
use App\Exceptions\FfmpegFailed;
use App\Support\CommandLine;
use App\Support\ConversionControl;
use App\Support\FileRewrite;
use App\Support\PausableProcess;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final class RunFfmpeg
{
    public const int MAX_OUTPUT_BYTES = 65_536;

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(Closure(): void): void)|null  $onStart
     * @param  (Closure(): void)|null  $onFinishing
     */
    public function handle(FfmpegCommand $command, ?Closure $onProgress = null, ?Closure $onStart = null, ?ConversionControl $control = null, ?Closure $onFinishing = null): ?string
    {
        /** @var PausableProcess|null $process */
        $process = null;
        $furthest = 0.0;

        $arguments = [
            config()->string('cidarr.ffmpeg'),
            '-loglevel', 'warning',
            '-nostats', // the progress lines replace the status line ffmpeg normally redraws on stderr
            '-progress', 'pipe:1', // writes key=value progress blocks (frame, out_time_us, progress=continue|end) to stdout about twice a second
            ...$command->arguments,
        ];

        Log::debug('Running '.CommandLine::format($arguments));

        $process = new PausableProcess(Process::forever()->start($arguments, function (string $type, string $output) use ($onProgress, $command, &$process, &$furthest): void {
            if ($type !== 'out' || $onProgress === null) {
                return;
            }

            $seconds = $this->secondsEncoded($output, $command);

            if ($seconds === null) {
                return;
            }

            $furthest = max($furthest, $seconds);
            $elapsed = $process?->activeSeconds() ?? 0.0;
            $onProgress(new ConversionProgress(seconds: $furthest, speed: $elapsed > 0 ? $furthest / $elapsed : null));
        }), $control);

        if ($onStart !== null) {
            $onStart($process->stop(...));
        }

        $result = $process->wait(onCheck: $onFinishing === null || ! $command->movesIndexToFront() ? null : $this->finishingReporter($process, $command, $onFinishing, $onProgress, $furthest));
        $errors = self::errorsFrom($result);
        $capturedOutput = $this->tailOutput($errors);

        if ($result->failed()) {
            $summary = Str::limit($errors, 500) ?: "ffmpeg exited with code {$result->exitCode()}.";

            throw new FfmpegFailed($summary, $capturedOutput);
        }

        return $capturedOutput;
    }

    /**
     * @param  Closure(): void  $onFinishing
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @return Closure(): void
     */
    private function finishingReporter(PausableProcess $process, FfmpegCommand $command, Closure $onFinishing, ?Closure $onProgress, float &$furthest): Closure
    {
        $startedAt = null;

        return function () use ($process, $command, $onFinishing, $onProgress, &$furthest, &$startedAt): void {
            $share = FileRewrite::share($process->id(), $command->output);

            if ($share === null) {
                return;
            }

            if ($startedAt === null) {
                $startedAt = $process->activeSeconds();
                $onFinishing();
            }

            if ($onProgress !== null) {
                $seconds = $share * $furthest;
                $elapsed = $process->activeSeconds() - $startedAt;
                $onProgress(new ConversionProgress(seconds: $seconds, speed: $elapsed >= 1 ? $seconds / $elapsed : null));
            }
        };
    }

    public static function errorsFrom(ProcessResult $result): string
    {
        return Str::of($result->errorOutput())
            ->replaceMatches('/^x265 \[error\]: unable to set thread affinity for NUMA node mask\R?/m', '') // x265 prints this for every thread in a Docker container, and the encode is fine without it
            ->replaceMatches('/^Svt\[info\].*\R?/m', '') // SVT-AV1 always prints its version and settings
            ->trim()
            ->toString();
    }

    private function tailOutput(string $errors): ?string
    {
        if ($errors === '') {
            return null;
        }

        if (strlen($errors) <= self::MAX_OUTPUT_BYTES) {
            return $errors;
        }

        $tail = substr($errors, -self::MAX_OUTPUT_BYTES);
        $newline = strpos($tail, "\n");

        if ($newline !== false) {
            $tail = substr($tail, $newline + 1);
        }

        return "... [truncated]\n{$tail}";
    }

    private function secondsEncoded(string $output, FfmpegCommand $command): ?float
    {
        $microseconds = Str::matchAll('/out_time_us=(\d+)/', $output)->last();
        $frames = Str::matchAll('/frame=(\d+)/', $output)->last();
        $frameRate = $command->frameRate?->value();

        return collect([
            $microseconds === null ? null : (int) $microseconds / 1_000_000,
            // ffmpeg 7.0 to 8.1 report out_time as the slowest output stream, which stalls on sparse subtitle tracks; fixed upstream after 8.1 in https://github.com/FFmpeg/FFmpeg/commit/b7b01a860acb639b1ef2a707c6fc45a331a12fda
            $frames === null || ! $frameRate ? null : (int) $frames / $frameRate,
        ])->filter(fn (?float $seconds): bool => $seconds !== null)->max();
    }
}

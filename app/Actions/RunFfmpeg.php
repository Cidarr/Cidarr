<?php

namespace App\Actions;

use App\Data\ConversionProgress;
use App\Data\FfmpegCommand;
use App\Exceptions\FfmpegFailed;
use Closure;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

final class RunFfmpeg
{
    public const int MAX_OUTPUT_BYTES = 65_536;

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    public function handle(FfmpegCommand $command, ?Closure $onProgress = null, ?Closure $onStart = null): ?string
    {
        $startedAt = now();
        $furthest = 0.0;

        $process = Process::forever()->start([
            config()->string('cidarr.ffmpeg'),
            '-loglevel', 'warning',
            '-nostats', // the progress lines replace the status line ffmpeg normally redraws on stderr
            '-progress', 'pipe:1', // writes key=value progress blocks (frame, out_time_us, progress=continue|end) to stdout about twice a second
            ...$command->arguments,
        ], function (string $type, string $output) use ($onProgress, $command, $startedAt, &$furthest): void {
            if ($type !== 'out' || $onProgress === null) {
                return;
            }

            $seconds = $this->secondsEncoded($output, $command);

            if ($seconds === null) {
                return;
            }

            $furthest = max($furthest, $seconds);
            $elapsed = $startedAt->diffInSeconds(now());
            $onProgress(new ConversionProgress(seconds: $furthest, speed: $elapsed > 0 ? $furthest / $elapsed : null));
        });

        if ($onStart !== null) {
            $onStart(function () use ($process): void {
                $process->stop(2);
            });
        }

        try {
            $result = $process->wait();
        } catch (Throwable $exception) {
            $process->stop(2);

            throw $exception;
        }

        $capturedOutput = $this->tailOutput($result->errorOutput());

        if ($result->failed()) {
            $summary = Str::limit(trim($result->errorOutput()), 500) ?: "ffmpeg exited with code {$result->exitCode()}.";

            throw new FfmpegFailed($summary, $capturedOutput);
        }

        return $capturedOutput;
    }

    private function tailOutput(string $stderr): ?string
    {
        $trimmed = trim($stderr);

        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) <= self::MAX_OUTPUT_BYTES) {
            return $trimmed;
        }

        $tail = substr($trimmed, -self::MAX_OUTPUT_BYTES);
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

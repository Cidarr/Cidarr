<?php

namespace App\Actions;

use App\Support\ConversionControl;
use App\Support\ProcessPool;
use Closure;
use Generator;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;

final readonly class BenchmarkSceneWorkers
{
    public const int CLIP_FRAMES = 24;

    private const int CLIPS = 16;

    private const float WORTHWHILE_GAIN = 1.05;

    /**
     * @param  Closure(string): Generator<int, array<int, string>, ProcessResult, mixed>  $encodeClip
     * @param  Closure(int): void  $onTrial
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    public function handle(string $directory, Closure $encodeClip, Closure $onTrial, ?Closure $onStart = null, ?ConversionControl $control = null): int
    {
        $workers = 1;
        $onTrial($workers);
        $seconds = $this->secondsWith($workers, $directory, $encodeClip, $onStart, $control);

        while (true) {
            $onTrial($workers + 1);
            $secondsWithOneMore = $this->secondsWith($workers + 1, $directory, $encodeClip, $onStart, $control);

            if ($seconds / $secondsWithOneMore < self::WORTHWHILE_GAIN) {
                Log::info("Encoding {$workers} scenes at once: one more is less than 5% faster.");

                return $workers;
            }

            $workers++;
            $seconds = $secondsWithOneMore;
        }
    }

    /**
     * @param  Closure(string): Generator<int, array<int, string>, ProcessResult, mixed>  $encodeClip
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function secondsWith(int $workers, string $directory, Closure $encodeClip, ?Closure $onStart, ?ConversionControl $control): float
    {
        $paths = collect(range(1, self::CLIPS))->map(fn (int $clip): string => "{$directory}/benchmark-{$clip}.test");
        $pool = new ProcessPool($workers, $control);

        try {
            $pool->run($paths->map($encodeClip), $onStart);

            $seconds = $pool->activeSeconds();
            Log::debug('Encoding '.self::CLIPS.' test clips took '.Number::format($seconds, maxPrecision: 1)." s with {$workers} at once.");

            return $seconds;
        } finally {
            File::delete($paths->all());
        }
    }
}

<?php

namespace App\Actions;

use App\Data\ConversionProgress;
use App\Data\FfmpegCommand;
use App\Data\FrameSize;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Support\ConversionControl;
use Closure;
use Illuminate\Support\Facades\File;

final readonly class EncodeInTwoPasses
{
    private const float FIRST_PASS_SHARE = 0.2;

    public function __construct(private RunFfmpeg $runFfmpeg) {}

    public static function statisticsPrefixFor(string $output): string
    {
        return "{$output}.pass";
    }

    public static function forget(string $output): void
    {
        File::delete(File::glob(addcslashes(self::statisticsPrefixFor($output), '*?[]\\').'*'));
    }

    public static function statisticsBytesFor(MediaInfo $source, PlaybackProfile $profile): int
    {
        $video = $source->primaryVideo();

        if ($video === null) {
            return 0;
        }

        $size = FrameSize::output($video, $profile);
        $macroblocks = intdiv($size->width + 15, 16) * intdiv($size->height + 15, 16);
        $frames = ($source->duration ?? 0.0) * ($video->frameRate?->value() ?? 0.0);

        return (int) ($frames * $macroblocks * 2); // x264 writes 2 bytes per macroblock for every frame that other frames refer to
    }

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(string): void)|null  $onDetail
     * @param  (Closure(Closure(): void): void)|null  $onStart
     * @param  (Closure(): void)|null  $onFinishing
     */
    public function handle(FfmpegCommand $command, ?float $duration, ?Closure $onProgress = null, ?Closure $onDetail = null, ?Closure $onStart = null, ?ConversionControl $control = null, ?Closure $onFinishing = null): ?string
    {
        $firstPassSeconds = 0.0;
        $isFinishing = false;

        try {
            if ($onDetail !== null) {
                $onDetail('Pass 1 of 2: analysing the video');
            }

            $this->runFfmpeg->handle($command->firstPass(), function (ConversionProgress $progress) use ($onProgress, $duration, &$firstPassSeconds): void {
                $firstPassSeconds = $progress->speed ? $progress->seconds / $progress->speed : 0.0;

                if ($onProgress !== null && $duration !== null) {
                    $onProgress($this->overall($progress->seconds * self::FIRST_PASS_SHARE, $firstPassSeconds));
                }
            }, $onStart, $control);

            if ($onDetail !== null) {
                $onDetail('Pass 2 of 2: encoding the video');
            }

            return $this->runFfmpeg->handle($command, function (ConversionProgress $progress) use ($onProgress, $duration, &$firstPassSeconds, &$isFinishing): void {
                if ($onProgress === null) {
                    return;
                }

                $onProgress($duration === null || $isFinishing ? $progress : $this->overall(
                    $duration * self::FIRST_PASS_SHARE + $progress->seconds * (1 - self::FIRST_PASS_SHARE),
                    $firstPassSeconds + ($progress->speed ? $progress->seconds / $progress->speed : 0.0),
                ));
            }, $onStart, $control, $onFinishing === null ? null : function () use ($onFinishing, &$isFinishing): void {
                $isFinishing = true;
                $onFinishing();
            });
        } finally {
            self::forget($command->output);
        }
    }

    private function overall(float $seconds, float $elapsed): ConversionProgress
    {
        return new ConversionProgress(seconds: $seconds, speed: $elapsed > 0 ? $seconds / $elapsed : null);
    }
}

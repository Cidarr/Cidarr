<?php

namespace App\Actions;

use App\Data\ConversionProgress;
use App\Data\FfmpegCommand;
use App\Data\Scene;
use App\Data\SceneList;
use App\Data\VideoStream;
use App\Exceptions\FfmpegFailed;
use App\Exceptions\ScenesNotSupported;
use App\Support\ConversionControl;
use App\Support\PausableProcess;
use App\Support\SceneStream;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use SplFileObject;

final readonly class DetectScenes
{
    private const int MIN_SCENE_FRAMES = 24;

    private const int MAX_SCENE_SECONDS = 10;

    private const int SCENE_CHANGES_BYTES = 1_048_576;

    private const int FRAME_COUNT_BYTES = 1_024;

    public function __construct(private RunFfmpeg $runFfmpeg) {}

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(Closure(): void): void)|null  $onStart
     * @param  (Closure(Scene): void)|null  $onScene
     */
    public function handle(
        FfmpegCommand $command,
        VideoStream $video,
        ?Closure $onProgress = null,
        ?Closure $onStart = null,
        ?ConversionControl $control = null,
        ?Closure $onScene = null,
    ): SceneList {
        $sourceRate = $video->frameRate?->value() ?? 0.0;
        $outputRate = $command->frameRate?->value() ?? $sourceRate;
        $avScenechange = config()->string('cidarr.av_scenechange');

        if ($sourceRate <= 0 || $outputRate <= 0) {
            throw new ScenesNotSupported('its frame rate is unknown');
        }

        if (! is_executable($avScenechange)) {
            throw new ScenesNotSupported("av-scenechange was not found at {$avScenechange}");
        }

        $framesPerOutputFrame = max(1, (int) round($sourceRate / $outputRate));
        $directory = sys_get_temp_dir().'/cidarr-scenes-'.Str::uuid()->toString();
        $timesPath = "{$directory}/times.txt";
        $pipePath = "{$directory}/video.y4m";
        $detectedPath = "{$directory}/detected.json";

        File::ensureDirectoryExists($directory);
        posix_mkfifo($pipePath, 0600);

        $detection = new PausableProcess(Process::forever()->start([
            'sh', '-c', 'exec "$0" - --min-scenecut "$1" --max-scenecut "$2" < "$3" > "$4"',
            $avScenechange,
            (string) self::MIN_SCENE_FRAMES,
            (string) (int) round($sourceRate * self::MAX_SCENE_SECONDS),
            $pipePath,
            $detectedPath,
        ]), $control);
        $stream = $onScene === null ? null : new SceneStream($timesPath, $sourceRate, $framesPerOutputFrame, $onScene);

        try {
            $this->runFfmpeg->handle($this->decodeCommand($command, $video, $timesPath, $pipePath), function (ConversionProgress $progress) use ($onProgress, $stream, $detection): void {
                $stream?->read($detection->latestErrorOutput());

                if ($onProgress !== null) {
                    $onProgress($progress);
                }
            }, $onStart, $control);
            $result = $detection->wait();

            if ($result->failed()) {
                throw new FfmpegFailed('Finding the scenes failed: '.Str::of($result->errorOutput())->replaceMatches('/^\d+\R/m', '')->trim()->limit(300));
            }

            $list = $this->scenes(
                times: File::lines($timesPath)->filter(fn (string $line): bool => $line !== '')->map(fn (string $line): float => (float) $line)->values()->all(),
                detected: $this->detected($detectedPath),
                sourceRate: $sourceRate,
                framesPerOutputFrame: $framesPerOutputFrame,
            );
            $stream?->finish($list->scenes);

            return $list;
        } finally {
            $detection->stop();
            File::deleteDirectory($directory);
        }
    }

    /**
     * @return Fluent<string, mixed>
     */
    private function detected(string $path): Fluent
    {
        // av-scenechange writes {"scene_changes":[...],"scores":{...},"frame_count":...,"speed":...}, and the scores take about 150 bytes for every frame
        $file = new SplFileObject($path);
        $start = (string) $file->fread(self::SCENE_CHANGES_BYTES);
        $file->fseek(max(0, File::size($path) - self::FRAME_COUNT_BYTES));
        $end = (string) $file->fread(self::FRAME_COUNT_BYTES);

        return new Fluent([
            'scene_changes' => json_decode(Str::match('/"scene_changes":(\[[^\]]*\])/', $start), true),
            'frame_count' => Str::match('/"frame_count":(\d+)/', $end),
        ]);
    }

    private function decodeCommand(FfmpegCommand $command, VideoStream $video, string $timesPath, string $pipePath): FfmpegCommand
    {
        return new FfmpegCommand(
            arguments: collect([
                '-hide_banner',
                '-nostdin',
                '-y',
                '-i', (string) $command->input,
                '-map', "0:{$video->index}",
                '-fps_mode', 'passthrough', // never drops or repeats frames, so the frame numbers match the source
                '-stats_enc_pre:v', $timesPath, // writes one line for every frame
                '-stats_enc_pre_fmt:v', '{ti}', // the frame's time in seconds
                '-pix_fmt', $video->bitDepth > 8 ? 'yuv420p10le' : 'yuv420p',
                '-strict', '-1', // yuv4mpegpipe only writes 10-bit video with this
                '-f', 'yuv4mpegpipe',
                $pipePath,
            ]),
            steps: collect(),
            tracks: collect(),
            output: $pipePath,
            frameRate: $video->frameRate,
        );
    }

    /**
     * @param  array<int, float>  $times
     * @param  Fluent<string, mixed>  $detected
     */
    private function scenes(array $times, Fluent $detected, float $sourceRate, int $framesPerOutputFrame): SceneList
    {
        $frameCount = count($times);

        if ($times === [] || $detected->integer('frame_count') !== $frameCount) {
            throw new ScenesNotSupported('its frames could not be read');
        }

        if ($framesPerOutputFrame > 1) {
            $this->ensureSteadyFrames($times, $sourceRate);
        }

        /** @var Collection<int, int> $starts */
        $starts = $detected->collect('scene_changes')
            ->map(fn (int $frame): int => Scene::startingFrame($frame, $framesPerOutputFrame))
            ->prepend(0)
            ->unique()
            ->values();

        return new SceneList(
            scenes: $starts->map(fn (int $start, int $number): Scene => Scene::between($number, $start, $starts->get($number + 1, $frameCount), $times, $sourceRate, $framesPerOutputFrame)),
            videoStart: max(0.0, $times[0]),
        );
    }

    /**
     * @param  non-empty-array<int, float>  $times
     */
    private function ensureSteadyFrames(array $times, float $frameRate): void
    {
        foreach ($times as $number => $time) {
            if (abs($time - $times[0] - $number / $frameRate) > 0.5 / $frameRate) {
                throw new ScenesNotSupported('its frames are not evenly spaced');
            }
        }
    }
}

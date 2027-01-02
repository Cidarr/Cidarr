<?php

namespace App\Actions;

use App\Data\CloudScene;
use App\Data\ConversionProgress;
use App\Data\EncodingSettings;
use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Data\Scene;
use App\Data\SceneEncodeResult;
use App\Data\SceneList;
use App\Data\VideoStream;
use App\Exceptions\FfmpegFailed;
use App\Exceptions\ScenesNotSupported;
use App\Exceptions\ServiceConnectionFailed;
use App\Support\CloudScenes;
use App\Support\CommandLine;
use App\Support\ConversionControl;
use App\Support\CrfSearch;
use App\Support\Duration;
use App\Support\Processor;
use App\Support\ProcessPool;
use App\Support\SceneProgress;
use App\Support\Stopwatch;
use App\Support\VmafMeasurement;
use Closure;
use Generator;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use SplFileInfo;

final readonly class EncodeScenes
{
    private const int MAX_ATTEMPTS = 3;

    public function __construct(
        private DetectScenes $detectScenes,
        private AnalyseMediaFile $analyseMediaFile,
        private BenchmarkSceneWorkers $benchmarkSceneWorkers,
        private DeployCloudWorker $deployCloudWorker,
    ) {}

    public static function directoryFor(string $path): string
    {
        return File::dirname($path).'/.cidarr-scenes-'.hash('xxh128', File::basename($path));
    }

    public static function forget(string $path): void
    {
        File::deleteDirectory(self::directoryFor($path));
    }

    /**
     * @param  (Closure(string): void)|null  $onDetail
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    public function handle(
        MediaInfo $source,
        PlaybackProfile $profile,
        FfmpegCommand $command,
        ?Closure $onDetail = null,
        ?Closure $onProgress = null,
        ?Closure $onStart = null,
        ?ConversionControl $control = null,
    ): SceneEncodeResult {
        $video = $source->primaryVideo();
        $input = $command->input;

        if ($video === null || $input === null) {
            throw new ScenesNotSupported('it has no video to encode');
        }

        $this->ensureSupported($source, $video, $command);

        $directory = self::directoryFor($input);
        $cloud = $this->cloudScenes($directory, $profile, $onDetail);
        $cloudStopwatch = new Stopwatch($control);
        $steps = $cloud === null ? 3 : 2;
        $encodingStep = 'Step '.($steps - 1)." of {$steps}:";

        try {
            $list = $this->sceneList($directory, $source, $profile, $command, $video, $onDetail, $onProgress, $onStart, $control, $cloud, $cloudStopwatch);

            if ($cloud !== null) {
                $finished = $this->finishedScenes($directory)->keys()->reject(fn (int $number): bool => $cloud->has($number));
                $list->scenes->whereNotIn('number', $finished)->each(fn (Scene $scene) => $cloud->add($this->cloudScene($scene, $profile, $command, $video)));
                $this->waitForCloud($cloud, $list, $finished, $cloudStopwatch, $source, $onDetail, $onProgress, $onStart, $control);
            }
        } finally {
            $cloud?->close();
        }

        $finished = $this->finishedScenes($directory);
        $waiting = $list->scenes->whereNotIn('number', $finished->keys());

        if ($finished->isNotEmpty()) {
            Log::debug(Number::format($finished->count()).' of '.Number::format($list->scenes->count()).' scenes were already finished.');
        }

        if ($waiting->isNotEmpty()) {
            $progress = new SceneProgress($list->scenes, $finished->keys());
            $sceneTotal = Number::format($list->scenes->count());

            $report = function () use ($progress, $sceneTotal, $encodingStep, $onDetail): void {
                if ($onDetail !== null) {
                    $onDetail("{$encodingStep} Encoding scenes, ".Number::format($progress->scenesDone())." of {$sceneTotal} done");
                }
            };

            $report();

            if ($onProgress !== null && $source->duration !== null) {
                $onProgress($progress->progress($source->duration, 0));
            }

            $pool = new ProcessPool($this->workers($list, $command, $video, $directory, $encodingStep, $onDetail, $onStart, $control), $control);
            $report();

            $example = $waiting->firstOrFail();
            $exampleCrf = CrfSearch::firstGuess($this->maxCrf($command));
            Log::debug('Every scene is encoded like this: '.CommandLine::format(
                $this->encodeArguments($example, $command, $this->sourceArguments($example, $command, $video), $exampleCrf, $this->testPath($directory, $example, $exampleCrf)),
            ));

            $encodedVideo = null;
            $scoreThreads = Processor::threads();
            $tasks = $waiting
                ->keyBy('number')
                ->map(function (Scene $scene) use ($profile, $command, $video, $directory, $scoreThreads, $progress, $report, $pool, &$encodedVideo): Generator {
                    return $this->encodeScene($scene, $profile, $command, $video, $directory, $scoreThreads, $encodedVideo, $progress, $report, $pool);
                });

            $pool->run($tasks, $onStart, function (int $number, string $output) use ($progress, $pool, $source, $onProgress): void {
                $progress->record($number, $output);

                if ($onProgress !== null && $source->duration !== null) {
                    $onProgress($progress->progress($source->duration, $pool->activeSeconds()));
                }
            });
        }

        return $this->result($directory, $list, $command, $video, $steps);
    }

    /**
     * @param  (Closure(string): void)|null  $onDetail
     */
    private function cloudScenes(string $directory, PlaybackProfile $profile, ?Closure $onDetail): ?CloudScenes
    {
        $settings = EncodingSettings::current();

        if (! $settings->encodesInCloud($profile)) {
            return null;
        }

        try {
            $this->deployCloudWorker->handle($onDetail, onlyWhenChanged: true);
        } catch (ServiceConnectionFailed $exception) {
            if (! $settings->cloudFallback) {
                throw new FfmpegFailed("Encoding in the cloud can't start: {$exception->getMessage()}");
            }

            Log::warning("Encoding in the cloud can't start, so the scenes are encoded on this server instead: {$exception->getMessage()}");

            return null;
        }

        return new CloudScenes(EncodingSettings::current()->cloudEncoder(), $directory, fn (CloudScene $cloudScene, float $crf, float $score): string => $this->scenePath($directory, $cloudScene->scene, $crf, $score), $settings->cloudFallback);
    }

    /**
     * @param  Collection<int, int>  $finished
     * @param  (Closure(string): void)|null  $onDetail
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function waitForCloud(CloudScenes $cloud, SceneList $list, Collection $finished, Stopwatch $stopwatch, MediaInfo $source, ?Closure $onDetail, ?Closure $onProgress, ?Closure $onStart, ?ConversionControl $control): void
    {
        $sceneTotal = Number::format($list->scenes->count());
        $resumedSeconds = (float) $list->scenes->whereIn('number', $finished)->sum('duration');
        $finishedBefore = $finished->count();

        if ($onStart !== null) {
            $onStart(static function (): void {});
        }

        $cloud->wait(function () use ($cloud, $stopwatch, $sceneTotal, $resumedSeconds, $finishedBefore, $source, $onDetail, $onProgress): void {
            if ($onDetail !== null) {
                $onDetail('Step 1 of 2: Encoding scenes, '.Number::format($finishedBefore + $cloud->finishedCount())." of {$sceneTotal} done, ".Number::format($cloud->encodingCount()).' in the cloud');
            }

            if ($onProgress !== null && $source->duration !== null) {
                $onProgress($this->cloudProgress($cloud, $source->duration, $stopwatch, $resumedSeconds));
            }
        }, $control);
    }

    private function cloudProgress(CloudScenes $cloud, float $duration, Stopwatch $stopwatch, float $resumedSeconds = 0.0): ConversionProgress
    {
        $activeSeconds = $stopwatch->activeSeconds();

        return new ConversionProgress(
            seconds: min($duration, $resumedSeconds + $cloud->finishedSeconds()),
            speed: $cloud->finishedSeconds() <= 0 || $activeSeconds < SceneProgress::SECONDS_BEFORE_SPEED ? null : $cloud->finishedSeconds() / $activeSeconds,
        );
    }

    private function cloudScene(Scene $scene, PlaybackProfile $profile, FfmpegCommand $command, VideoStream $video): CloudScene
    {
        $isUhd = max($video->width, $video->height) > 2560;
        $threads = $isUhd ? 8 : 4;
        $source = ['-seek_timestamp', '1', '-ss', $this->seconds($scene->start), '-i', '{input}']; // the cut scene keeps the timestamps of the whole video, and seek_timestamp makes -ss use them

        return new CloudScene(
            input: (string) $command->input,
            stream: $video->index,
            scene: $scene,
            instance: ['vcpu' => $threads, 'memoryMib' => $threads * 2048, 'diskMb' => 6000],
            instructions: [
                'frameCount' => $scene->frameCount,
                'target' => $profile->smartQualityTarget,
                'maxCrf' => $this->maxCrf($command),
                'encode' => collect($this->encodeArguments($scene, $command, [...$source, '-map', '0:0'], '{crf}', '{output}'))
                    ->skip(1)
                    ->map(fn (string $argument): string => Str::of($argument)->replaceMatches('/(^|:)pools=\d+/', "\$1pools={$threads}")->toString())
                    ->values()
                    ->all(),
                'reference' => $source,
                'referenceFilter' => $this->sceneFilter($scene, $command->referenceFilter()).',',
            ],
        );
    }

    /**
     * @param  (Closure(string): void)|null  $onDetail
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function workers(SceneList $list, FfmpegCommand $command, VideoStream $video, string $directory, string $step, ?Closure $onDetail, ?Closure $onStart, ?ConversionControl $control): int
    {
        $path = "{$directory}/workers";

        if (File::isFile($path)) {
            $workers = max(1, (int) File::get($path));
            Log::debug("Encoding {$workers} scenes at once, as measured earlier.");

            return $workers;
        }

        $first = $list->scenes->first() ?? throw new ScenesNotSupported('no scenes were found');
        $frameCount = min(BenchmarkSceneWorkers::CLIP_FRAMES, $first->frameCount);
        $clip = new Scene(
            number: $first->number,
            start: $first->start,
            end: $list->videoStart + $first->duration * ($frameCount - 0.25) / $first->frameCount,
            frameCount: $frameCount,
            duration: $first->duration,
        );
        $report = function (int $workers) use ($step, $onDetail): void {
            if ($onDetail !== null) {
                $onDetail("{$step} Measuring how many scenes to encode at once: {$workers}");
            }
        };

        $workers = $this->benchmarkSceneWorkers->handle(
            $directory,
            fn (string $path): Generator => $this->withRetries($clip, fn (): Generator => $this->encode($clip, $this->encodeArguments($clip, $command, $this->sourceArguments($clip, $command, $video), CrfSearch::firstGuess($this->maxCrf($command)), $path)), fn () => $report(1)),
            $report,
            $onStart,
            $control,
        );

        File::put($path, (string) $workers);

        return $workers;
    }

    private function ensureSupported(MediaInfo $source, VideoStream $video, FfmpegCommand $command): void
    {
        $vmaf = config()->string('cidarr.vmaf');
        $reason = match (true) {
            $source->isLegacyContainer() => 'only MKV and MP4 files can be cut precisely',
            $command->optionValue('-filter_complex') !== null => 'a subtitle is burned into the picture',
            $video->mayHaveVariableFrameRate() => 'its frame rate varies',
            ! is_executable($vmaf) => "vmaf was not found at {$vmaf}",
            default => null,
        };

        if ($reason !== null) {
            throw new ScenesNotSupported($reason);
        }
    }

    /**
     * @param  (Closure(string): void)|null  $onDetail
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function sceneList(string $directory, MediaInfo $source, PlaybackProfile $profile, FfmpegCommand $command, VideoStream $video, ?Closure $onDetail, ?Closure $onProgress, ?Closure $onStart, ?ConversionControl $control, ?CloudScenes $cloud, Stopwatch $cloudStopwatch): SceneList
    {
        $path = "{$directory}/scenes.json";
        $key = $this->settingsKey($profile, $command);
        $scenesKey = $this->scenesKey($command);
        $list = null;

        if (File::isFile($path)) {
            /** @var array{key: string, scenesKey?: string, videoStart: float|int, scenes: array<int, array{number: int, start: float|int, end: float|int|null, frameCount: int, duration: float|int}>} $saved */
            $saved = File::json($path);

            if ($saved['key'] === $key || ($saved['scenesKey'] ?? null) === $scenesKey) {
                $list = new SceneList(collect($saved['scenes'])->map(fn (array $scene): Scene => Scene::fromArray($scene)), (float) $saved['videoStart']);
            }

            if ($list !== null && $saved['key'] === $key) {
                File::delete($this->files($directory, '.test')->all());
                $this->logScenes($list);

                return $list;
            }
        }

        File::deleteDirectory($directory);
        File::ensureDirectoryExists($directory);

        $reported = '';
        $onScene = $cloud === null ? null : fn (Scene $scene) => $cloud->add($this->cloudScene($scene, $profile, $command, $video));
        $isReused = $list !== null;
        $stopwatch = new Stopwatch($control);
        $list ??= $this->detectScenes->handle($command, $video, function (ConversionProgress $progress) use ($source, $onDetail, $onProgress, $cloud, $cloudStopwatch, &$reported): void {
            $cloud?->update();
            $detail = $cloud === null
                ? 'Step 1 of 3: Finding scenes'
                : 'Step 1 of 2: Encoding scenes, '.Number::format($cloud->finishedCount()).' done, '.Number::format($cloud->encodingCount()).' in the cloud';

            if ($onDetail !== null && $detail !== $reported) {
                $reported = $detail;
                $onDetail($detail);
            }

            if ($onProgress !== null && $source->duration !== null) {
                $onProgress($cloud === null ? $progress : $this->cloudProgress($cloud, $source->duration, $cloudStopwatch));
            }
        }, $onStart, $control, $onScene);

        $this->logScenes($list, $isReused ? null : $stopwatch->activeSeconds());

        File::replace($path, collect([
            'key' => $key,
            'scenesKey' => $scenesKey,
            'videoStart' => $list->videoStart,
            'scenes' => $list->scenes->map(fn (Scene $scene): array => $scene->toArray())->all(),
        ])->toJson());

        return $list;
    }

    private function logScenes(SceneList $list, ?float $secondsToFind = null): void
    {
        $durations = $list->scenes->pluck('duration');
        $seconds = fn (float $seconds): string => Number::format($seconds, maxPrecision: 1).' s';

        Log::debug(collect([
            Number::format($list->scenes->count()).' scenes '.($secondsToFind === null ? 'were found earlier' : 'found in '.Duration::short($secondsToFind)),
            Number::format($list->scenes->sum('frameCount')).' frames',
            "the shortest scene is {$seconds((float) $durations->min())}",
            "the longest {$seconds((float) $durations->max())}",
        ])->join(', ').'.');
    }

    private function scenesKey(FfmpegCommand $command): string
    {
        return hash('xxh128', collect([...$this->fileIdentity($command), $command->frameRate?->toString('/')])->toJson());
    }

    /**
     * @return array{string, int|null, int|null}
     */
    private function fileIdentity(FfmpegCommand $command): array
    {
        $input = (string) $command->input;

        return [
            $input,
            File::isFile($input) ? File::size($input) : null,
            File::isFile($input) ? File::lastModified($input) : null,
        ];
    }

    private function settingsKey(PlaybackProfile $profile, FfmpegCommand $command): string
    {
        return hash('xxh128', collect([
            ...$this->fileIdentity($command),
            $command->optionValue('-filter:v:0'),
            $command->videoEncoderOptions()->all(),
            $profile->smartQualityTarget,
        ])->toJson());
    }

    /**
     * @param  Closure(): void  $report
     * @return Generator<int, array<int, string>, ProcessResult, void>
     */
    private function encodeScene(Scene $scene, PlaybackProfile $profile, FfmpegCommand $command, VideoStream $video, string $directory, int $scoreThreads, ?VideoStream &$encodedVideo, SceneProgress $progress, Closure $report, ProcessPool $pool): Generator
    {
        $best = yield from $this->withRetries(
            $scene,
            function () use ($scene, $profile, $command, $video, $directory, $scoreThreads, &$encodedVideo, $progress, $pool): Generator {
                return yield from $this->findBestTest($scene, $profile, $command, $video, $directory, $scoreThreads, $encodedVideo, $progress, $pool);
            },
            function () use ($scene, $progress, $report): void {
                $progress->restartScene($scene->number);
                $report();
            },
        );

        File::move($best['path'], $this->scenePath($directory, $scene, $best['crf'], $best['score']));
        $progress->finishScene($scene);
        $report();
    }

    /**
     * @return Generator<int, array<int, string>, ProcessResult, array{path: string, crf: float, score: float}>
     */
    private function findBestTest(Scene $scene, PlaybackProfile $profile, FfmpegCommand $command, VideoStream $video, string $directory, int $scoreThreads, ?VideoStream &$encodedVideo, SceneProgress $progress, ProcessPool $pool): Generator
    {
        $search = new CrfSearch(
            (float) $profile->smartQualityTarget,
            $command->hardware?->qualityStep((string) $command->qualityOption(), $command->encodesAv1()) ?? 0.25,
            $this->maxCrf($command),
        );
        $pathFor = fn (float $crf): string => $this->testPath($directory, $scene, $crf);
        $tested = collect();
        $encodeSeconds = 0.0;
        $scoreSeconds = 0.0;

        while (($crf = $search->next()) !== null) {
            $path = $pathFor($crf);

            $startedAt = $pool->activeSeconds();
            yield from $this->encode($scene, $this->encodeArguments($scene, $command, $this->sourceArguments($scene, $command, $video), $crf, $path));
            $encodedAt = $pool->activeSeconds();
            $encodeSeconds += $encodedAt - $startedAt;
            $progress->finishStep($scene);

            $encodedVideo ??= $this->analyseMediaFile->handle($path)->primaryVideo() ?? throw new FfmpegFailed('the test has no video.');
            $search->record($crf, yield from $this->score($scene, $command, $video, $encodedVideo, $scoreThreads, $path));
            $scoreSeconds += $pool->activeSeconds() - $encodedAt;
            $progress->finishStep($scene);

            $tested->push($path);
            File::delete($tested->reject($pathFor($search->best()['crf'] ?? $crf))->all());
        }

        $best = $search->best() ?? throw new FfmpegFailed('it was not tested.');

        $path = $pathFor($best['crf']);
        $this->logScene($scene, $search, $best['crf'], $path, $progress->sceneCount(), $encodeSeconds, $scoreSeconds);

        return ['path' => $path, ...$best];
    }

    private function maxCrf(FfmpegCommand $command): float
    {
        return $command->encodesAv1() ? CrfSearch::MAX_AV1_CRF : CrfSearch::MAX_CRF;
    }

    private function logScene(Scene $scene, CrfSearch $search, float $crf, string $path, int $sceneCount, float $encodeSeconds, float $scoreSeconds): void
    {
        $size = File::size($path);

        Log::debug('Scene '.Number::format($scene->position()).' of '.Number::format($sceneCount).': '.collect([
            Number::format($scene->frameCount).' frames at '.Duration::clock($scene->start),
            ...$search->tests()->map(fn (array $test): string => "CRF {$test['crf']} = ".Number::format($test['score'], precision: 1)),
            "chose {$crf}",
            Number::fileSize($size, maxPrecision: 1),
            Number::format($size * 8 / $scene->duration / 1_000_000, maxPrecision: 1).' Mbps',
            'encoding '.Number::format($encodeSeconds, maxPrecision: 1).' s',
            'scoring '.Number::format($scoreSeconds, maxPrecision: 1).' s',
        ])->join(', '));
    }

    private function scenePath(string $directory, Scene $scene, float $crf, float $score): string
    {
        return "{$directory}/{$this->fileNumber($scene)}_{$crf}_{$score}.scene";
    }

    private function testPath(string $directory, Scene $scene, float $crf): string
    {
        return "{$directory}/{$this->fileNumber($scene)}-{$crf}.test";
    }

    private function fileNumber(Scene $scene): string
    {
        return Str::padLeft((string) $scene->number, 6, '0');
    }

    /**
     * @return Generator<int, array<int, string>, ProcessResult, float>
     */
    private function score(Scene $scene, FfmpegCommand $command, VideoStream $video, VideoStream $encoded, int $scoreThreads, string $path): Generator
    {
        $measurement = new VmafMeasurement($encoded, $scoreThreads);

        try {
            return $measurement->score(yield $measurement->command(
                encodedInput: ['-i', $path],
                referenceInput: [...($command->hardware?->filters !== null ? $command->hardware->inputArguments() : []), '-ss', $this->seconds($scene->start), '-i', (string) $command->input],
                referenceStream: "0:{$video->index}",
                referenceFilter: $this->sceneFilter($scene, $command->referenceFilter()).',',
            ), $scene->frameCount);
        } finally {
            $measurement->deleteLog();
        }
    }

    /**
     * @param  array<int, string>  $arguments
     * @return Generator<int, array<int, string>, ProcessResult, mixed>
     */
    private function encode(Scene $scene, array $arguments): Generator
    {
        $problem = self::problem($scene->frameCount, yield $arguments);

        if ($problem !== null) {
            throw new FfmpegFailed($problem);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): Generator<int, array<int, string>, ProcessResult, TResult>  $attempt
     * @param  Closure(): void  $onFailure
     * @return Generator<int, array<int, string>, ProcessResult, TResult>
     */
    private function withRetries(Scene $scene, Closure $attempt, Closure $onFailure): Generator
    {
        for ($number = 1; ; $number++) {
            try {
                return yield from $attempt();
            } catch (FfmpegFailed $exception) {
                $onFailure();
                Log::warning("Encoding scene {$scene->position()} failed, attempt {$number} of ".self::MAX_ATTEMPTS.": {$exception->getMessage()}");

                if ($number === self::MAX_ATTEMPTS) {
                    throw new FfmpegFailed("Encoding scene {$scene->position()} failed ".self::MAX_ATTEMPTS." times: {$exception->getMessage()} The finished scenes are kept, so a retry continues where this stopped.");
                }
            }
        }
    }

    public static function problem(int $expectedFrames, ProcessResult $result): ?string
    {
        if ($result->failed()) {
            return Str::limit(RunFfmpeg::errorsFrom($result), 300);
        }

        $frameCount = (int) Str::matchAll('/^frame=\s*(\d+)/m', $result->output())->last();

        return $frameCount === $expectedFrames ? null : "it has {$frameCount} frames instead of {$expectedFrames}.";
    }

    /**
     * @return array<int, string>
     */
    private function sourceArguments(Scene $scene, FfmpegCommand $command, VideoStream $video): array
    {
        return [
            ...($command->hardware?->inputArguments() ?? []),
            '-ss', $this->seconds($scene->start),
            '-i', (string) $command->input,
            '-map', "0:{$video->index}",
        ];
    }

    /**
     * @param  array<int, string>  $sourceArguments
     * @return array<int, string>
     */
    private function encodeArguments(Scene $scene, FfmpegCommand $command, array $sourceArguments, float|string $crf, string $path): array
    {
        $options = $command->videoEncoderOptions();
        $filter = $this->sceneFilter($scene, $command->pictureFilter());
        $qualityOption = $command->qualityOption() ?? '-crf:v:0';
        $encoder = $command->optionValue('-c:v:0');
        $quality = [$qualityOption, (string) $crf];

        if ($command->hardware !== null) {
            ['filter' => $sceneFilter, 'quality' => $sceneQuality] = $command->hardware->sceneQuality($qualityOption, (float) $command->qualityValue((float) $crf), $command->encodesTenBit(), $command->encodesAv1());
            $quality = [$qualityOption, (string) $sceneQuality];
            $filter = collect([$filter, $sceneFilter])->filter()->join(',');
            $options->push('-g:v:0', (string) $scene->frameCount); // leaves one keyframe, at the start of the scene
        } elseif ($encoder === 'libx265') {
            $options = $this->withEncoderParams($options, '-x265-params:v:0', 'keyint=-1:scenecut=0:log-level=error'); // keyint=-1 and scenecut=0 leave one keyframe, at the start of the scene
        } elseif ($encoder === 'libsvtav1') {
            $options = $this->withEncoderParams($options, '-svtav1-params:v:0', "keyint=-1:scd=0:crf={$crf}"); // keyint=-1 and scd=0 leave one keyframe, at the start of the scene, and ffmpeg's own -crf rounds to whole numbers for SVT-AV1
            $quality = [];
        } else {
            $options->push('-x264-params:v:0', 'stitchable=1:keyint=infinite:scenecut=0'); // stitchable keeps the stream headers independent of the CRF, so scenes can be joined; the other two leave one keyframe, at the start of the scene
        }

        return [
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-nostats',
            '-progress', 'pipe:1',
            '-y',
            ...$sourceArguments,
            '-filter:v:0', $filter,
            ...$options->all(),
            ...$quality,
            '-f', 'mp4',
            $path,
        ];
    }

    /**
     * @param  Collection<int, string>  $options
     * @return Collection<int, string>
     */
    private function withEncoderParams(Collection $options, string $option, string $params): Collection
    {
        $position = $options->search($option, true);

        return $position === false
            ? $options->push($option, $params)
            : $options->put($position + 1, "{$options->get($position + 1)}:{$params}");
    }

    private function sceneFilter(Scene $scene, ?string $pictureFilter): string
    {
        return collect([
            $scene->end === null ? null : 'trim=end='.$this->seconds($scene->end - $scene->start),
            'setpts=PTS-STARTPTS',
            $pictureFilter,
        ])->filter()->join(',');
    }

    private function result(string $directory, SceneList $list, FfmpegCommand $command, VideoStream $video, int $steps): SceneEncodeResult
    {
        $finished = $this->finishedScenes($directory);

        if ($finished->count() !== $list->scenes->count()) {
            throw new FfmpegFailed("{$finished->count()} of {$list->scenes->count()} scenes were encoded.");
        }

        $listPath = "{$directory}/scenes.txt";
        File::put($listPath, $list->scenes
            ->map(fn (Scene $scene): string => "file '{$finished[$scene->number]['file']}'\nduration ".$this->seconds($scene->duration))
            ->prepend('ffconcat version 1.0')
            ->join("\n")."\n");

        $lowestCrf = (float) $finished->min('crf');
        $highestCrf = (float) $finished->max('crf');
        $vmaf = $list->scenes->sum(fn (Scene $scene): float => $finished[$scene->number]['score'] * $scene->frameCount) / $list->scenes->sum('frameCount');
        $sceneCount = Number::format($list->scenes->count());

        return new SceneEncodeResult(
            command: $command->withJoinedScenes($listPath, $list->videoStart, $video, "CRF {$lowestCrf} to {$highestCrf} in {$sceneCount} scenes, VMAF ".Number::format($vmaf, maxPrecision: 1)),
            sceneCount: $list->scenes->count(),
            lowestCrf: $lowestCrf,
            highestCrf: $highestCrf,
            vmaf: $vmaf,
            steps: $steps,
        );
    }

    /**
     * @return Collection<int, array{file: string, crf: float, score: float}>
     */
    private function finishedScenes(string $directory): Collection
    {
        return $this->files($directory, '.scene')->mapWithKeys(function (string $path): array {
            [$number, $crf, $score] = Str::of(File::name($path))->explode('_')->all();

            return [(int) $number => ['file' => File::basename($path), 'crf' => (float) $crf, 'score' => (float) $score]];
        });
    }

    /**
     * @return Collection<int, string>
     */
    private function files(string $directory, string $extension): Collection
    {
        return collect(File::files($directory))
            ->map(fn (SplFileInfo $file): string => $file->getPathname())
            ->filter(fn (string $path): bool => Str::endsWith($path, $extension))
            ->values();
    }

    private function seconds(float $seconds): string
    {
        return sprintf('%.6F', $seconds);
    }
}

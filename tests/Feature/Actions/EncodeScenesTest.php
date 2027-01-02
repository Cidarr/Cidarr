<?php

use App\Actions\AnalyseMediaFile;
use App\Actions\ConvertMediaFile;
use App\Actions\CutScene;
use App\Actions\DetectScenes;
use App\Actions\EncodeScenes;
use App\Data\ConversionProgress;
use App\Data\PlaybackProfile;
use App\Data\QueueSettings;
use App\Data\Scene;
use App\Data\SceneEncodeResult;
use App\Enums\ConversionStatus;
use App\Enums\VideoCodec;
use App\Exceptions\ConversionCancelled;
use App\Exceptions\ConversionFailed;
use App\Models\Conversion;
use App\Support\ConversionControl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

pest()->group('ffmpeg');

beforeEach(function () {
    Storage::fake();

    if (collect(['ffmpeg', 'ffprobe', 'vmaf', 'av_scenechange'])->contains(fn (string $tool): bool => ! is_executable(config()->string("cidarr.{$tool}")))) {
        $this->markTestSkipped('ffmpeg, vmaf or av-scenechange is not installed');
    }
});

function videoWithThreeScenes(string $rate, string ...$options): string
{
    $path = Storage::path('Film (2005) [1080p]/Film [1080p].mkv');
    File::ensureDirectoryExists(File::dirname($path));

    Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', "testsrc2=size=320x240:rate={$rate}:duration=1.2",
        '-f', 'lavfi', '-i', "testsrc2=size=320x240:rate={$rate}:duration=1.2,hflip,lutyuv=y=val/3",
        '-f', 'lavfi', '-i', "testsrc=size=320x240:rate={$rate}:duration=1.2",
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=3.6',
        '-filter_complex', '[0:v][1:v][2:v]concat=n=3,format=yuv420p[v]', '-map', '[v]', '-map', '3:a',
        '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '10', '-c:a', 'aac',
        ...$options,
        $path,
    ])->throw();

    return $path;
}

function perSceneProfile(string $builtIn = 'universal'): PlaybackProfile
{
    return new PlaybackProfile(...array_replace(get_object_vars($builtIn === 'av1' ? PlaybackProfile::universal() : PlaybackProfile::{$builtIn}()), [
        'videoPreset' => 'ultrafast',
        'perSceneQuality' => true,
        ...($builtIn === 'av1' ? ['videoCodec' => VideoCodec::Av1] : []),
    ]));
}

function encodeScenes(string $input, PlaybackProfile $profile, ?ConversionControl $control = null, ?Closure $onProgress = null): SceneEncodeResult
{
    $source = app(AnalyseMediaFile::class)->handle($input);
    $command = app(ConvertMediaFile::class)->plan($source, $profile, $input, Storage::path('output.mp4'), forceReencode: true);

    return app(EncodeScenes::class)->handle($source, $profile, $command, $onProgress, control: $control);
}

/**
 * @return array{frames: int, lowest: float}
 */
function compareFrames(string $converted, string $original, string $originalFilter): array
{
    $output = Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-i', $converted, '-i', $original,
        '-lavfi', "[0:v]setpts=N/TB[converted];[1:v]{$originalFilter}setpts=N/TB[original];[converted][original]psnr",
        '-f', 'null', '-',
    ])->throw()->errorOutput();

    return [
        'frames' => (int) Str::matchAll('/frame=\s*(\d+)/', $output)->last(),
        'lowest' => (float) Str::match('/min:([\d.]+)/', $output),
    ];
}

test('joins separately encoded scenes into one video with every frame in place', function (string $builtIn, string $rate, array $options, string $originalFilter, int $frames, string $codec) {
    $input = videoWithThreeScenes($rate, ...$options);
    $result = encodeScenes($input, perSceneProfile($builtIn));

    Process::run([config()->string('cidarr.ffmpeg'), '-y', ...$result->command->arguments])->throw();

    $original = app(AnalyseMediaFile::class)->handle($input);
    $converted = app(AnalyseMediaFile::class)->handle($result->command->output);

    expect($result->sceneCount)->toBe(3)
        ->and(compareFrames($result->command->output, $input, $originalFilter))->frames->toBe($frames)->lowest->toBeGreaterThan(28.0)
        ->and($converted->primaryVideo()?->codec)->toBe($codec)
        ->and($converted->audioStreams)->toHaveCount(1)
        ->and($converted->duration)->toEqualWithDelta($original->duration, 0.1);
})->with([
    'H.264' => ['universal', '24000/1001', [], '', 87, 'h264'],
    'H.265' => ['spaceSaver', '24000/1001', [], '', 87, 'hevc'],
    'AV1' => ['av1', '24000/1001', [], '', 87, 'av1'],
    'halved frame rate' => ['universal', '50', [], "select='not(mod(n,2))',", 90, 'h264'],
    'video that starts after the audio' => ['universal', '25', ['-bsf:v', 'setts=ts=TS+500'], '', 90, 'h264'],
]);

test('finds the scenes of a long film without reading the scores of every frame into memory', function () {
    $input = videoWithThreeScenes('25');
    $source = app(AnalyseMediaFile::class)->handle($input);
    $command = app(ConvertMediaFile::class)->plan($source, perSceneProfile(), $input, Storage::path('output.mp4'), forceReencode: true);
    $score = '{"inter_cost":118.44666666666667,"imp_block_cost":2.2716666666666665,"backward_adjusted_cost":2.4966666666666697,"forward_adjusted_cost":0.0,"threshold":158.58750000000003}';
    Storage::put('av-scenechange', <<<SH
        #!/bin/sh
        cat > /dev/null
        printf '{"scene_changes":[0,30,60],"scores":{"0":{}'
        seq 1 200000 | sed 's/.*/,"&":{$score}/' | tr -d '\n'
        printf '},"frame_count":90,"speed":250.5}'
        SH);
    chmod(Storage::path('av-scenechange'), 0755);
    config()->set('cidarr.av_scenechange', Storage::path('av-scenechange'));
    memory_reset_peak_usage();
    $memoryBefore = memory_get_usage();

    $list = app(DetectScenes::class)->handle($command, $source->primaryVideo());

    expect($list->scenes->pluck('frameCount')->all())->toBe([30, 30, 30])
        ->and(memory_get_peak_usage() - $memoryBefore)->toBeLessThan(10 * 1024 * 1024);
});

test('reports each scene while it still searches for the next ones, in the order of the final list', function () {
    $input = videoWithThreeScenes('25');
    $source = app(AnalyseMediaFile::class)->handle($input);
    $command = app(ConvertMediaFile::class)->plan($source, perSceneProfile(), $input, Storage::path('output.mp4'), forceReencode: true);
    $sawFirstScene = Storage::path('saw-first-scene');
    Storage::put('av-scenechange', <<<SH
        #!/bin/bash
        head -c 9000000 > /dev/null
        echo 30 >&2
        for attempt in {1..100}; do [ -e "{$sawFirstScene}" ] && break; sleep 0.1; done
        cat > /dev/null
        [ -e "{$sawFirstScene}" ] || exit 1
        echo 60 >&2
        printf '{"scene_changes":[0,30,60],"scores":{},"frame_count":90,"speed":250.5}'
        SH);
    chmod(Storage::path('av-scenechange'), 0755);
    config()->set('cidarr.av_scenechange', Storage::path('av-scenechange'));
    $reported = collect();

    $list = app(DetectScenes::class)->handle($command, $source->primaryVideo(), onScene: function (Scene $scene) use ($reported, $sawFirstScene): void {
        $reported->push($scene);
        touch($sawFirstScene);
    });

    expect($reported->all())->toHaveCount(3)->toEqual($list->scenes->all());
});

test('cuts a scene into a file that holds exactly the same frames', function (string $rate, array $options) {
    $input = videoWithThreeScenes($rate, ...$options);
    $source = app(AnalyseMediaFile::class)->handle($input);
    $video = $source->primaryVideo();
    $command = app(ConvertMediaFile::class)->plan($source, perSceneProfile(), $input, Storage::path('output.mp4'), forceReencode: true);
    $frames = fn (Scene $scene, string $stream, string ...$inputOptions): array => Str::matchAll('/[0-9a-f]{32}/', Process::run([
        config()->string('cidarr.ffmpeg'), '-loglevel', 'error', '-ss', sprintf('%.6F', $scene->start), ...$inputOptions,
        '-map', $stream, '-vf', ($scene->end === null ? '' : sprintf('trim=end=%.6F,', $scene->end - $scene->start)).'setpts=PTS-STARTPTS', '-f', 'framemd5', '-',
    ])->throw()->output())->all();

    app(DetectScenes::class)->handle($command, $video)->scenes->each(function (Scene $scene) use ($input, $video, $frames): void {
        $path = Storage::path("{$scene->number}.mkv");
        app(CutScene::class)->handle($input, $video->index, $scene, $path);

        expect($frames($scene, '0:0', '-seek_timestamp', '1', '-i', $path))
            ->toHaveCount($scene->frameCount)
            ->toBe($frames($scene, "0:{$video->index}", '-i', $input));
    });
})->with([
    'scenes that start at a keyframe' => ['25', []],
    'scenes that start between keyframes' => ['24000/1001', ['-g', '12', '-sc_threshold', '0', '-bf', '2']],
    'video that starts after the audio' => ['25', ['-bsf:v', 'setts=ts=TS+500']],
]);

test('only encodes the scenes that were not finished when it was interrupted', function () {
    $input = videoWithThreeScenes('25');
    $profile = perSceneProfile();
    encodeScenes($input, $profile);

    $scenes = collect(File::files(EncodeScenes::directoryFor($input)))
        ->map(fn (SplFileInfo $file): string => $file->getPathname())
        ->filter(fn (string $path): bool => Str::endsWith($path, '.scene'))
        ->values();
    $scenes->each(fn (string $path) => touch($path, now()->subDay()->getTimestamp()));
    File::delete($scenes->pull(1));

    $result = encodeScenes($input, $profile);
    clearstatcache();

    expect($result->sceneCount)->toBe(3)
        ->and($scenes->every(fn (string $path): bool => File::lastModified($path) < now()->subHour()->getTimestamp()))->toBeTrue();
});

test('freezes the scenes while the queue is paused, and stops them when the conversion is cancelled', function () {
    $input = videoWithThreeScenes('25');
    $conversion = Conversion::factory()->converting()->create();
    $wasPaused = false;

    Conversion::updated(function (Conversion $updated) use (&$wasPaused): void {
        if ($updated->wasChanged('paused_at') && $updated->paused_at !== null) {
            $wasPaused = true;
            Conversion::query()->whereKey($updated->id)->update(['cancel_requested' => true]);
        }
    });

    expect(fn () => encodeScenes(
        $input,
        perSceneProfile(),
        new ConversionControl($conversion),
        fn (string $detail) => Str::endsWith($detail, 'of 3 done') ? new QueueSettings(paused: true)->save() : null,
    ))->toThrow(ConversionCancelled::class);

    expect($wasPaused)->toBeTrue()
        ->and($conversion->fresh()->paused_at)->toBeNull()
        ->and(Process::run(['pgrep', '-f', Str::after(EncodeScenes::directoryFor($input), '.')])->output())->toBe('');
});

test('goes straight to the scenes, and only takes Smart Quality samples when the video cannot be cut', function (array $options, string $fileName, bool $takesSamples) {
    $path = Storage::path($fileName);
    Process::run([config()->string('cidarr.ffmpeg'), '-i', videoWithThreeScenes('25'), ...$options, $path])->throw();
    $profile = perSceneProfile();
    $source = app(AnalyseMediaFile::class)->handle($path);
    $command = app(ConvertMediaFile::class)->plan($source, $profile, $path, Storage::path('film.mp4'), forceReencode: true);
    $phases = collect();

    app(ConvertMediaFile::class)->replace($source, $profile, $command, $path, useRecycleBin: false, onPhase: fn (ConversionStatus $phase) => $phases->push($phase));

    expect($phases->contains(ConversionStatus::Sampling))->toBe($takesSamples);
    Storage::assertExists('film.mp4');
})->with([
    'MKV' => [['-c', 'copy'], 'film.mkv', false],
    'AVI' => [['-c:v', 'mpeg4', '-c:a', 'mp3'], 'film.avi', true],
]);

test('tries a failing scene again, and keeps the finished scenes when it keeps failing', function (string $failingStep, int $failures, bool $succeeds) {
    $input = videoWithThreeScenes('25');
    $attempts = Storage::path('attempts');
    $ffmpeg = config()->string('cidarr.ffmpeg');
    Storage::put('ffmpeg', <<<SH
        #!/bin/sh
        step=encode
        case "\$*" in *yuv4mpegpipe*) step=score ;; esac
        case "\$step \$*" in "{$failingStep} "*.cidarr-scenes-*/000000-*)
            echo x >> "{$attempts}"
            [ "\$(wc -l < "{$attempts}")" -le {$failures} ] && exit 1 ;;
        esac
        exec {$ffmpeg} "\$@"
        SH);
    chmod(Storage::path('ffmpeg'), 0755);
    config()->set('cidarr.ffmpeg', Storage::path('ffmpeg'));
    $source = app(AnalyseMediaFile::class)->handle($input);
    $profile = perSceneProfile();
    $command = app(ConvertMediaFile::class)->plan($source, $profile, $input, Storage::path('film.mp4'), forceReencode: true);
    $convert = fn () => app(ConvertMediaFile::class)->handle($source, $profile, $command, Storage::path('film.mp4'));

    if ($succeeds) {
        $convert();

        Storage::assertExists('film.mp4');
        expect(EncodeScenes::directoryFor($input))->not->toBeDirectory();

        return;
    }

    expect($convert)->toThrow(ConversionFailed::class, 'failed 3 times')
        ->and(EncodeScenes::directoryFor($input).'/scenes.json')->toBeFile();
    Storage::assertMissing('film.mp4');
})->with([
    'encoding fails twice' => ['encode', 2, true],
    'encoding keeps failing' => ['encode', 1000, false],
    'scoring fails twice' => ['score', 2, true],
]);

test('reports progress that only goes up in every step and ends near the end of the video', function () {
    $input = videoWithThreeScenes('25');
    $step = '';
    $updates = collect();
    $source = app(AnalyseMediaFile::class)->handle($input);
    $command = app(ConvertMediaFile::class)->plan($source, perSceneProfile(), $input, Storage::path('output.mp4'), forceReencode: true);

    app(EncodeScenes::class)->handle($source, perSceneProfile(), $command, onDetail: function (string $detail) use (&$step): void {
        $step = Str::before($detail, ':');
    }, onProgress: function (ConversionProgress $progress) use ($updates, &$step): void {
        $updates->push(['step' => $step, 'seconds' => $progress->seconds]);
    });

    $steps = $updates->groupBy('step')->map->pluck('seconds');

    expect($steps->keys()->all())->toBe(['Step 1 of 3', 'Step 2 of 3'])
        ->and($steps->every(fn (Collection $seconds): bool => $seconds->all() === $seconds->sort()->values()->all()))->toBeTrue()
        ->and($steps->last()->last())->toBeGreaterThan(0.5 * $source->duration)->toBeLessThanOrEqual($source->duration);
});

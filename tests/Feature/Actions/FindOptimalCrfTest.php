<?php

use App\Actions\BuildFfmpegCommand;
use App\Actions\CheckPlaybackCompatibility;
use App\Actions\FindOptimalCrf;
use App\Actions\ParseFfprobeOutput;
use App\Actions\PickMainAudioTracks;
use App\Actions\PlanAudioTracks;
use App\Actions\PlanSubtitleTracks;
use App\Actions\PlanVideoTrack;
use App\Data\HardwareEncoder;
use App\Data\PlaybackProfile;
use App\Models\SystemEvent;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function smartQualityProfile(int $target = 95, int $fallbackCrf = 22): PlaybackProfile
{
    $universal = PlaybackProfile::universal();

    return new PlaybackProfile(
        name: 'Smart Universal',
        maxLongSide: $universal->maxLongSide,
        maxShortSide: $universal->maxShortSide,
        maxFrameRate: $universal->maxFrameRate,
        maxLevel: $universal->maxLevel,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: $universal->videoPreset,
        videoCrf: $fallbackCrf,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        smartQuality: true,
        smartQualityTarget: $target,
    );
}

function referenceClipProbe(int $width, int $height, string $frameRate): string
{
    return collect([
        'format' => ['filename' => 'ref.mkv', 'format_name' => 'matroska,webm', 'duration' => '30.0'],
        'streams' => [['index' => 0, ...compliantVideo(['codec_name' => 'ffv1', 'width' => $width, 'height' => $height, 'avg_frame_rate' => $frameRate, 'r_frame_rate' => $frameRate])]],
    ])->toJson();
}

/**
 * @param  array<int, string>  $arguments
 */
function fakeVmafResult(array $arguments, float $score): FakeProcessResult
{
    File::put((string) collect($arguments)->after('--output'), (string) json_encode(['frames' => [
        ['frameNum' => 0, 'metrics' => ['vmaf' => $score - 1]],
        ['frameNum' => 1, 'metrics' => ['vmaf' => $score + 1]],
    ]]));

    return Process::result();
}

test('binary searches to the highest CRF that meets the target VMAF score and cleans up sample files', function () {
    Storage::fake();
    $profile = smartQualityProfile(target: 95);
    $source = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mkv', 'format_name' => 'matroska,webm', 'duration' => '3600.0'],
        'streams' => [
            ['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])],
            ['index' => 1, ...audioTrack('aac', 2, disposition: ['default' => 1])],
        ],
    ]);

    $command = new BuildFfmpegCommand(
        new CheckPlaybackCompatibility(new PickMainAudioTracks),
        new PlanVideoTrack,
        new PlanAudioTracks,
        new PlanSubtitleTracks,
    )->handle($source, $profile, Storage::path('movie.mkv'), Storage::path('.movie.mp4.partial'));

    $triedCrfs = [];
    $lastCrf = null;

    Process::fake([
        '*' => function (PendingProcess $process) use (&$triedCrfs, &$lastCrf) {
            $args = $process->command;

            if ($args[0] === config()->string('cidarr.ffprobe')) {
                return Process::result(output: referenceClipProbe(1920, 1080, '24/1'));
            }

            if (in_array(config()->string('cidarr.vmaf'), $args, true)) {
                // Synthetic curve: CRF 25 -> 95.2, CRF 26 -> 94.4
                return fakeVmafResult($args, 95.2 - (($lastCrf - 25) * 0.8));
            }

            $crfIndex = array_search('-crf', $args, true);

            if ($crfIndex !== false) {
                $lastCrf = (int) $args[$crfIndex + 1];
                $triedCrfs[] = $lastCrf;
            }

            $output = end($args);

            if (is_string($output) && str_ends_with($output, '.mkv')) {
                File::put($output, 'sample');
            }

            return Process::result();
        },
    ]);

    $progress = [];
    $result = app(FindOptimalCrf::class)->handle(
        $source,
        $profile,
        $command,
        Storage::path(''),
        onProgress: function (string $detail) use (&$progress): void {
            $progress[] = $detail;
        },
    );

    expect($result->usedFallback)->toBeFalse()
        ->and($result->crf)->toBe(25)
        ->and($result->vmaf)->toBe(95.2)
        ->and($result->sampleCount)->toBe(5)
        ->and(count($triedCrfs))->toBeLessThanOrEqual(4)
        ->and($progress[0])->toBe('Extracting 5 reference samples…')
        ->and($progress[1])->toStartWith('Testing CRF 23 (pass 1 of 4)')
        ->and(Storage::allFiles())->toBe([]);
});

test('measures with the VMAF model made for the size and frame rate of the video', function (int $width, int $height, string $frameRate, string $model, ?string $scale) {
    Storage::fake();
    $source = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mkv', 'format_name' => 'matroska,webm', 'duration' => '3600.0'],
        'streams' => [['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])]],
    ]);
    $profile = smartQualityProfile();
    $command = new BuildFfmpegCommand(
        new CheckPlaybackCompatibility(new PickMainAudioTracks),
        new PlanVideoTrack,
        new PlanAudioTracks,
        new PlanSubtitleTracks,
    )->handle($source, $profile, Storage::path('movie.mkv'), Storage::path('.movie.mp4.partial'));

    $measurement = collect();

    Process::fake(['*' => function (PendingProcess $process) use (&$measurement, $width, $height, $frameRate) {
        $args = collect($process->command);

        if ($args->first() === config()->string('cidarr.ffprobe')) {
            return Process::result(output: referenceClipProbe($width, $height, $frameRate));
        }

        if (! $args->contains(config()->string('cidarr.vmaf'))) {
            return Process::result();
        }

        $measurement = $args;

        return fakeVmafResult($args->all(), 96.0);
    }]);

    app(FindOptimalCrf::class)->handle($source, $profile, $command, Storage::path(''));

    $scales = Str::matchAll('/scale=(\d+:\d+)/', $measurement->join(' '));

    expect($measurement->after('--model'))->toBe("version={$model}")
        ->and($scales->all())->toBe($scale === null ? [] : [$scale, $scale]);
})->with([
    '1080p' => [1920, 1080, '24000/1001', 'vmaf_v1.0.16_3d0h', null],
    '1080p at 60 fps' => [1920, 1080, '60000/1001', 'vmaf_v1.0.16_hfr_3d0h', null],
    'widescreen 1080p' => [1920, 800, '24/1', 'vmaf_v1.0.16_3d0h', null],
    '4K' => [3840, 1600, '24/1', 'vmaf_v1.0.16_1d5h_2160', null],
    '4K at 50 fps' => [3840, 2160, '50/1', 'vmaf_v1.0.16_hfr_1d5h_2160', null],
    'DVD is scaled up to 1080p' => [1024, 576, '25/1', 'vmaf_v1.0.16_3d0h', '1920:1080'],
    'portrait phone video is scaled up to 1080p' => [720, 1280, '30/1', 'vmaf_v1.0.16_3d0h', '1080:1920'],
]);

test('falls back to profile CRF for short videos or when sampling fails', function () {
    Storage::fake();
    $profile = smartQualityProfile(target: 95, fallbackCrf: 21);

    $shortSource = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'clip.mkv', 'format_name' => 'matroska,webm', 'duration' => '30.0'],
        'streams' => [
            ['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])],
            ['index' => 1, ...audioTrack('aac', 2, disposition: ['default' => 1])],
        ],
    ]);

    $builder = new BuildFfmpegCommand(
        new CheckPlaybackCompatibility(new PickMainAudioTracks),
        new PlanVideoTrack,
        new PlanAudioTracks,
        new PlanSubtitleTracks,
    );

    $shortCommand = $builder->handle($shortSource, $profile, Storage::path('clip.mkv'), Storage::path('.clip.mp4.partial'));
    $shortResult = app(FindOptimalCrf::class)->handle($shortSource, $profile, $shortCommand, Storage::path(''));

    expect($shortResult->usedFallback)->toBeTrue()
        ->and($shortResult->crf)->toBe(21);

    $longSource = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mkv', 'format_name' => 'matroska,webm', 'duration' => '3600.0'],
        'streams' => [
            ['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])],
            ['index' => 1, ...audioTrack('aac', 2, disposition: ['default' => 1])],
        ],
    ]);
    $longCommand = $builder->handle($longSource, $profile, Storage::path('movie.mkv'), Storage::path('.movie.mp4.partial'));

    Process::fake(['*' => Process::result(errorOutput: 'sample failed', exitCode: 1)]);

    $failedResult = app(FindOptimalCrf::class)->handle($longSource, $profile, $longCommand, Storage::path(''));

    expect($failedResult->usedFallback)->toBeTrue()
        ->and($failedResult->crf)->toBe(21)
        ->and(SystemEvent::query()->sole()->message)->toContain('movie.mkv', 'CRF 21', 'sample failed');
});

test('tests samples on the graphics card, also below the lowest CRF for the processor', function () {
    Storage::fake();
    $profile = smartQualityProfile(target: 95);
    $source = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mkv', 'format_name' => 'matroska,webm', 'duration' => '3600.0'],
        'streams' => [['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])]],
    ]);
    $command = new BuildFfmpegCommand(
        new CheckPlaybackCompatibility(new PickMainAudioTracks),
        new PlanVideoTrack,
        new PlanAudioTracks,
        new PlanSubtitleTracks,
    )->handle($source, $profile, Storage::path('movie.mkv'), Storage::path('.movie.mp4.partial'), hardware: HardwareEncoder::fromString('vaapi:/dev/dri/renderD128'));
    $reference = null;
    $sample = null;

    Process::fake(['*' => function (PendingProcess $process) use (&$reference, &$sample) {
        $arguments = collect($process->command);

        if ($arguments->first() === config()->string('cidarr.ffprobe')) {
            return Process::result(output: referenceClipProbe(1920, 1080, '24/1'));
        }

        if ($arguments->contains(config()->string('cidarr.vmaf'))) {
            return fakeVmafResult($arguments->all(), 95.2 - ((int) $sample->after('-qp') - 10) * 0.8);
        }

        $arguments->contains('ffv1') ? $reference = $arguments : $sample = $arguments;

        return Process::result();
    }]);

    $result = app(FindOptimalCrf::class)->handle($source, $profile, $command, Storage::path(''));

    expect($result->crf)->toBe(10)
        ->and($reference->join(' '))->not->toContain('hwupload')
        ->and($sample->join(' '))->toContain('vaapi=gpu:/dev/dri/renderD128', 'format=nv12,hwupload', 'h264_vaapi')
        ->and($command->withCrf($result->crf)->optionValue('-qp:v:0'))->toBe('10');
});

test('stays within the CRF range of the profile', function (float $scoreAtCrf20, int $expectedCrf) {
    Storage::fake();
    $profile = new PlaybackProfile(...array_replace(get_object_vars(smartQualityProfile(target: 95)), ['smartQualityMinCrf' => 5, 'smartQualityMaxCrf' => 40]));
    $source = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mkv', 'format_name' => 'matroska,webm', 'duration' => '3600.0'],
        'streams' => [['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])]],
    ]);
    $command = new BuildFfmpegCommand(
        new CheckPlaybackCompatibility(new PickMainAudioTracks),
        new PlanVideoTrack,
        new PlanAudioTracks,
        new PlanSubtitleTracks,
    )->handle($source, $profile, Storage::path('movie.mkv'), Storage::path('.movie.mp4.partial'));
    $crf = 0;

    Process::fake(['*' => function (PendingProcess $process) use (&$crf, $scoreAtCrf20) {
        $arguments = collect($process->command);

        if ($arguments->first() === config()->string('cidarr.ffprobe')) {
            return Process::result(output: referenceClipProbe(1920, 1080, '24/1'));
        }

        if ($arguments->contains(config()->string('cidarr.vmaf'))) {
            return fakeVmafResult($arguments->all(), $scoreAtCrf20 - ($crf - 20) * 0.1);
        }

        $crf = (int) ($arguments->after('-crf') ?? $crf);

        return Process::result();
    }]);

    expect(app(FindOptimalCrf::class)->handle($source, $profile, $command, Storage::path(''))->crf)->toBe($expectedCrf);
})->with([
    'an easy video' => [99.0, 40],
    'a video that never reaches the target' => [80.0, 5],
]);

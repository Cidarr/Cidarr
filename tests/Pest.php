<?php

use App\Actions\ParseFfprobeOutput;
use App\Data\MediaInfo;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * @return array<mixed>
 */
function probeFixture(string $name): array
{
    return new Filesystem()->json(__DIR__."/Fixtures/probes/{$name}.json", JSON_THROW_ON_ERROR);
}

function mediaInfoFixture(string $name): MediaInfo
{
    return new ParseFfprobeOutput()->handle(probeFixture($name));
}

/**
 * @param  array<int, array<string, mixed>>  $streams
 */
function mediaInfoWithStreams(array $streams, string $format = 'mov,mp4,m4a,3gp,3g2,mj2'): MediaInfo
{
    return new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mp4', 'format_name' => $format],
        'streams' => collect($streams)->map(fn (array $stream, int $index): array => ['index' => $index, ...$stream])->all(),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function compliantVideo(array $overrides = []): array
{
    return [
        'codec_type' => 'video', 'codec_name' => 'h264', 'profile' => 'High', 'level' => 41,
        'width' => 1920, 'height' => 1080, 'avg_frame_rate' => '24000/1001', 'pix_fmt' => 'yuv420p',
        'field_order' => 'progressive', 'sample_aspect_ratio' => '1:1', ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $tags
 * @param  array<string, int>  $disposition
 * @return array<string, mixed>
 */
function audioTrack(string $codec, int $channels, array $tags = [], array $disposition = []): array
{
    return [
        'codec_type' => 'audio', 'codec_name' => $codec, 'channels' => $channels, 'sample_rate' => '48000',
        'profile' => $codec === 'aac' ? 'LC' : null, 'tags' => ['language' => 'eng', ...$tags], 'disposition' => $disposition,
    ];
}

function generateClip(string $name, string ...$options): string
{
    $path = Storage::path($name);

    Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=25',
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
        '-t', '1', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-c:a', 'aac',
        ...$options,
        $path,
    ])->throw();

    return $path;
}

function fakeMountPoints(string ...$mountPoints): void
{
    Process::fake(["'findmnt'*" => function (PendingProcess $process) use ($mountPoints) {
        $target = (string) collect($process->command)->after('--target');
        $mountPoint = collect($mountPoints)
            ->map(fn (string $mountPoint): string => rtrim($mountPoint, '/'))
            ->filter(fn (string $mountPoint): bool => $target === $mountPoint || Str::startsWith($target, "{$mountPoint}/"))
            ->sortByDesc(fn (string $mountPoint): int => Str::length($mountPoint))
            ->first() ?? '/';

        return Process::result(output: "{$mountPoint}\n");
    }]);
}

/**
 * @return array<string, Closure(PendingProcess): mixed>
 */
function systemToolFakes(
    string $version = '8.1.3-Jellyfin',
    bool $hasTonemapx = true,
    bool $hasLibvmaf = true,
    bool $hasLibx264 = true,
    bool $hasOnlyFirstVframe = true,
    bool $hasFindmnt = true,
): array {
    return [
        "'findmnt' '--version'" => fn () => $hasFindmnt
            ? Process::result(output: "findmnt from util-linux 2.42.3\n")
            : Process::result(exitCode: 127),
        "*'-version'" => fn () => Process::result(output: "ffmpeg version {$version} Copyright (c) 2000-2025 the FFmpeg developers\n"),
        "*'-filters'" => fn () => Process::result(output: ' ... zscale            V->V       Apply resizing, colorspace and bit depth conversion.'."\n"
            .($hasLibvmaf ? " .. libvmaf           VV->V      Calculate the VMAF between two video streams.\n" : '')
            .($hasTonemapx ? " .S. tonemapx          V->V       SIMD optimized HDR to SDR tonemapping\n" : '')),
        "*'-encoders'" => fn () => Process::result(output: ' V....D libx265              libx265 H.265 / HEVC (codec hevc)'."\n"
            .($hasLibx264 ? " V....D libx264              libx264 H.264 / AVC / MPEG-4 AVC / MPEG-4 part 10 (codec h264)\n" : '')),
        "*'-h' 'long'" => fn () => Process::result(output: "-show_frames        show frames info\n"
            .($hasOnlyFirstVframe ? "-only_first_vframe  only show first video frame when show_frames is used\n" : '')),
    ];
}

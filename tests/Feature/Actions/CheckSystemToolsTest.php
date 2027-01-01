<?php

use App\Actions\CheckSystemTools;
use App\Data\HealthCheck;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['cidarr.ffmpeg' => PHP_BINARY, 'cidarr.ffprobe' => PHP_BINARY, 'cidarr.vmaf' => PHP_BINARY, 'cidarr.av_scenechange' => PHP_BINARY, 'cidarr.ffmpeg_version' => '8.1']);
});

/**
 * @return array<int, string>
 */
function systemToolMessages(): array
{
    return app(CheckSystemTools::class)->handle()->map(fn (HealthCheck $check): string => $check->message)->all();
}

test('accepts any jellyfin-ffmpeg patch release of the required version', function (string $version) {
    Process::fake(systemToolFakes(version: $version));

    expect(systemToolMessages())->toBe([]);
})->with(['8.1.3-Jellyfin', '8.1.9-Jellyfin']);

test('reports a jellyfin-ffmpeg of another version for both ffmpeg and ffprobe', function (string $version) {
    Process::fake(systemToolFakes(version: $version));

    expect(systemToolMessages())->toBe([
        'Cidarr needs jellyfin-ffmpeg 8.1.x, but ffmpeg at '.PHP_BINARY." is version {$version}. The Cidarr Docker image includes the right version.",
        'Cidarr needs jellyfin-ffmpeg 8.1.x, but ffprobe at '.PHP_BINARY." is version {$version}. The Cidarr Docker image includes the right version.",
    ]);
})->with(['8.0.2-Jellyfin', '8.2.0-Jellyfin']);

test('reports an ffmpeg that is not the jellyfin build, even with the right version', function () {
    Process::fake(systemToolFakes(version: '8.1.3'));

    expect(systemToolMessages()[0])->toBe('ffmpeg at '.PHP_BINARY.' is not jellyfin-ffmpeg (version 8.1.3). Cidarr needs jellyfin-ffmpeg 8.1.x for HDR tonemapping and probing. The Cidarr Docker image includes it.');
});

test('reports each missing feature Cidarr relies on', function (array $fakeOptions, string $message) {
    Process::fake(systemToolFakes(...$fakeOptions));

    expect(systemToolMessages())->toBe([Str::replace(':path', PHP_BINARY, $message)]);
})->with([
    'tonemapx' => [['hasTonemapx' => false], "ffmpeg at :path has no tonemapx filter, so Cidarr can't convert HDR or Dolby Vision files."],
    'libx264' => [['hasLibx264' => false], "ffmpeg at :path has no libx264 encoder, so Cidarr can't convert video."],
    '-only_first_vframe' => [['hasOnlyFirstVframe' => false], "ffprobe at :path has no -only_first_vframe option, so Cidarr can't read HDR10+ and interlacing details."],
    'findmnt' => [['hasFindmnt' => false], 'findmnt (from util-linux) was not found. Cidarr needs it to tell which disk a file is on, for Disk Space and the recycle bin.'],
]);

test('warns that Smart Quality falls back to a fixed CRF when vmaf is missing', function () {
    Process::fake(systemToolFakes());
    config(['cidarr.vmaf' => '/missing/vmaf']);

    expect(systemToolMessages())->toBe(["vmaf was not found at /missing/vmaf, so Smart Quality can't measure quality. Conversions use the profile's fixed CRF instead. The Cidarr Docker image includes it."]);
});

test('warns that per-scene quality falls back to Smart Quality when av-scenechange is missing', function () {
    Process::fake(systemToolFakes());
    config(['cidarr.av_scenechange' => '/missing/av-scenechange']);

    expect(systemToolMessages())->toBe(["av-scenechange was not found at /missing/av-scenechange, so per-scene quality can't split videos into scenes. Conversions use Smart Quality instead. The Cidarr Docker image includes it."]);
});

test('requires the jellyfin-ffmpeg version the Docker image installs', function () {
    $installed = Str::match('#jellyfin-ffmpeg/releases/download/v(\d+\.\d+)\.#', File::get(base_path('Dockerfile')));

    expect((require base_path('config/cidarr.php'))['ffmpeg_version'])->toBe($installed);
});

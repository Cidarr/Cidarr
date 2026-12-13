<?php

use App\Actions\AnalyseMediaFile;
use Illuminate\Support\Facades\Storage;

pest()->group('ffmpeg');

beforeEach(function () {
    Storage::fake();

    if (! is_executable(config()->string('cidarr.ffmpeg')) || ! is_executable(config()->string('cidarr.ffprobe'))) {
        $this->markTestSkipped('ffmpeg is not installed');
    }
});

test('analyses a real file with ffprobe', function () {
    $path = generateClip('real.mkv');

    $info = app(AnalyseMediaFile::class)->handle($path);

    expect($info->fileName)->toBe('real.mkv')
        ->and($info->primaryVideo()?->codec)->toBe('h264')
        ->and($info->primaryVideo()?->width)->toBe(320)
        ->and($info->audioStreams[0]->codec)->toBe('aac');
});

test('detects whether an mp4 starts with its movie header', function (string $name, array $options, ?bool $faststart) {
    $path = generateClip($name, ...$options);

    $info = app(AnalyseMediaFile::class)->handle($path);

    expect($info->faststart)->toBe($faststart);
})->with([
    'mp4 with faststart' => ['faststart.mp4', ['-movflags', '+faststart'], true],
    'mp4 without faststart' => ['plain.mp4', [], false],
    'matroska' => ['plain.mkv', [], null],
]);

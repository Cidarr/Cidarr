<?php

use App\Actions\ProcessConversion;
use App\Data\MediaManagementSettings;
use App\Enums\ConversionStatus;
use App\Models\Conversion;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

pest()->group('ffmpeg');

beforeEach(function () {
    Storage::fake();
    fakeMountPoints(Storage::path(''));
});

test('fails a conversion before starting ffmpeg when disk space is insufficient', function () {
    if (! is_executable(config()->string('cidarr.ffmpeg')) || ! is_executable(config()->string('cidarr.ffprobe'))) {
        test()->markTestSkipped('ffmpeg is not installed');
    }

    Setting::write(MediaManagementSettings::MINIMUM_FREE_SPACE_MB, '100000000');

    $path = generateClip('low-space.mkv', '-r', '60');
    $conversion = Conversion::factory()->create(['path' => $path]);

    app(ProcessConversion::class)->handle($conversion);
    $conversion->refresh();

    expect($conversion->status)->toBe(ConversionStatus::Failed)
        ->and($conversion->error)->toContain('not enough free disk space')
        ->and($conversion->started_at)->toBeNull();
    Storage::assertExists('low-space.mkv');
    Storage::assertMissing('low-space.mp4');
});

test('proceeds with conversion when free space check is skipped', function () {
    if (! is_executable(config()->string('cidarr.ffmpeg')) || ! is_executable(config()->string('cidarr.ffprobe'))) {
        test()->markTestSkipped('ffmpeg is not installed');
    }

    Setting::write(MediaManagementSettings::MINIMUM_FREE_SPACE_MB, '100000000');
    Setting::write(MediaManagementSettings::SKIP_FREE_SPACE_CHECK, '1');

    $path = generateClip('skip-space-check.mkv', '-r', '60');
    $conversion = Conversion::factory()->create(['path' => $path]);

    app(ProcessConversion::class)->handle($conversion);
    $conversion->refresh();

    expect($conversion->status)->toBe(ConversionStatus::Done);
    Storage::assertExists('skip-space-check.mp4');
});

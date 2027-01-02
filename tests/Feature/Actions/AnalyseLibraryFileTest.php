<?php

use App\Actions\AnalyseLibraryFile;
use App\Enums\MediaFileStatus;
use App\Models\ArrConnection;
use App\Models\MediaFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
});

test('marks a compliant file as matching its profile and caches its tracks and checks', function () {
    Storage::put('movie.mp4', pack('N', 8).'moov'.pack('N', 8).'mdat');
    $path = Storage::path('movie.mp4');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::result(output: collect(probeFixture('library/h264-aac-mp4'))->toJson()),
    ]);

    $file = MediaFile::factory()->create(['path' => $path, 'arr_path' => $path]);

    app(AnalyseLibraryFile::class)->handle($file);
    $file->refresh();

    expect($file->status)->toBe(MediaFileStatus::MatchesProfile)
        ->and($file->analysed_at)->not->toBeNull()
        ->and($file->file_size)->toBe(16)
        ->and($file->file_mtime)->not->toBeNull()
        ->and($file->planned_steps)->toBe([])
        ->and($file->error)->toBeNull()
        ->and($file->checks)->toBeArray()->not->toBeEmpty()
        ->and($file->media_info)->toHaveKeys(['container', 'duration', 'faststart', 'video', 'audio', 'subtitles'])
        ->and($file->media_info['video'])->toHaveCount(1)
        ->and($file->media_info['video'][0]['codec'])->toBe('h264');
});

test('marks a non-compliant file as needs work and caches planned steps', function () {
    Storage::put('movie.mkv', 'fake-mkv-content');
    $path = Storage::path('movie.mkv');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::result(output: collect(probeFixture('library/h264-dts'))->toJson()),
    ]);

    $file = MediaFile::factory()->create(['path' => $path, 'arr_path' => $path]);

    app(AnalyseLibraryFile::class)->handle($file);
    $file->refresh();

    expect($file->status)->toBe(MediaFileStatus::NeedsWork)
        ->and($file->planned_steps)->toBeArray()->not->toBeEmpty()
        ->and(collect($file->checks)->where('passed', false)->isNotEmpty())->toBeTrue()
        ->and($file->error)->toBeNull();
});

test('skips re-probing when the file on disk has not changed since the last analysis', function () {
    Storage::put('movie.mp4', pack('N', 8).'moov'.pack('N', 8).'mdat');
    $path = Storage::path('movie.mp4');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::result(output: collect(probeFixture('library/h264-aac-mp4'))->toJson()),
    ]);

    $file = MediaFile::factory()->create(['path' => $path, 'arr_path' => $path]);
    $action = app(AnalyseLibraryFile::class);

    $action->handle($file);
    $action->handle($file->fresh() ?? $file);

    Process::assertRanTimes(
        fn (PendingProcess $process): bool => is_array($process->command) && ($process->command[0] ?? null) === config()->string('cidarr.ffprobe'),
        1,
    );
});

test('marks a file as missing with a path-mapping hint when it does not exist on disk', function () {
    $radarr = ArrConnection::factory()->create(['name' => 'Radarr']);
    $file = MediaFile::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => '/movies/Missing.mkv',
        'path' => Storage::path('missing.mkv'),
    ]);

    Process::fake();

    app(AnalyseLibraryFile::class)->handle($file);
    $file->refresh();

    expect($file->status)->toBe(MediaFileStatus::Missing)
        ->and($file->error)->toContain('Remote Path Mapping')
        ->and($file->planned_steps)->toBeNull();

    Process::assertNothingRan();
});

test('marks a file as error when ffprobe fails', function () {
    Storage::put('corrupt.mkv', 'not-a-video');
    $path = Storage::path('corrupt.mkv');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::result(errorOutput: 'Invalid data found when processing input', exitCode: 1),
    ]);

    $file = MediaFile::factory()->create(['path' => $path, 'arr_path' => $path]);

    app(AnalyseLibraryFile::class)->handle($file);
    $file->refresh();

    expect($file->status)->toBe(MediaFileStatus::Error)
        ->and($file->error)->toContain('Invalid data found when processing input')
        ->and($file->analysed_at)->not->toBeNull();
});

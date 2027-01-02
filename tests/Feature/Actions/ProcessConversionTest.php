<?php

use App\Actions\AnalyseMediaFile;
use App\Actions\ProcessConversion;
use App\Data\EncodingSettings;
use App\Data\QueueSettings;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Http\Integrations\Arr\Requests\TriggerCommand;
use App\Http\Integrations\MediaBrowser\Requests\GetVirtualFolders;
use App\Http\Integrations\MediaBrowser\Requests\ReportUpdatedMedia;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\MediaFile;
use App\Models\Profile;
use App\Models\ServiceConnection;
use App\Models\Setting;
use App\Models\SystemEvent;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    Storage::fake();
    fakeMountPoints(Storage::path(''));
});

function runConversion(Conversion $conversion): Conversion
{
    app(ProcessConversion::class)->handle($conversion);

    return $conversion->fresh() ?? throw new RuntimeException('The conversion disappeared.');
}

function requireFfmpeg(): void
{
    if (! is_executable(config()->string('cidarr.ffmpeg')) || ! is_executable(config()->string('cidarr.ffprobe'))) {
        test()->markTestSkipped('ffmpeg is not installed');
    }
}

test('converts a real file, replaces the original and records what it did', function () {
    requireFfmpeg();
    $radarr = ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_version' => 'v3']);
    Saloon::fake([
        TriggerCommand::class => MockResponse::make(['id' => 1, 'name' => 'RescanMovie', 'status' => 'queued'], 201),
    ]);
    $path = generateClip('my movie.mkv', '-r', '60');

    $conversion = runConversion(Conversion::factory()->create([
        'path' => $path,
        'arr_connection_id' => $radarr->id,
        'arr_entity_id' => 15,
    ]));

    expect($conversion->status)->toBe(ConversionStatus::Done)
        ->and($conversion->output_path)->toBe(Storage::path('my movie.mp4'))
        ->and($conversion->recycled_path)->toBeNull()
        ->and(collect($conversion->checks)->where('passed', false)->pluck('label')->all())->toContain('Container', 'Frame rate')
        ->and($conversion->command)->toStartWith(config()->string('cidarr.ffmpeg').' ')
        ->and($conversion->command)->toContain('libx264')
        ->and($conversion->command)->toContain(escapeshellarg($path));
    Storage::assertExists('my movie.mp4');
    Storage::assertMissing('my movie.mkv');
    Storage::assertMissing('.my movie.mp4.partial');
})->group('ffmpeg');

test('rewrites an H.264 level header in place with real ffmpeg instead of re-encoding', function () {
    requireFfmpeg();
    $path = generateClip('level51.mp4', '-level', '5.1', '-ac', '2', '-movflags', '+faststart');

    $conversion = runConversion(Conversion::factory()->create(['path' => $path]));
    $converted = app(AnalyseMediaFile::class)->handle(Storage::path('level51.mp4'));

    expect($conversion->status)->toBe(ConversionStatus::Done)
        ->and(collect($conversion->checks)->where('passed', false)->pluck('label')->all())->toBe(['H.264 level'])
        ->and($conversion->command)->toContain('h264_metadata=level=4.1')
        ->and($conversion->command)->not->toContain('libx264')
        ->and($converted->primaryVideo()?->level)->toBe(41);
})->group('ffmpeg');

test('remuxes a legacy AVI container into MP4 with generated timestamps instead of re-encoding', function () {
    requireFfmpeg();
    $path = generateClip('legacy.avi', '-ac', '2');

    $conversion = runConversion(Conversion::factory()->create(['path' => $path]));

    expect($conversion->status)->toBe(ConversionStatus::Done)
        ->and($conversion->output_path)->toBe(Storage::path('legacy.mp4'))
        ->and($conversion->command)->toContain('-fflags +genpts')
        ->and($conversion->command)->not->toContain('libx264');
    Storage::assertExists('legacy.mp4');
    Storage::assertMissing('legacy.avi');
})->group('ffmpeg');

test('tells the media servers about the new file after replacing the original', function () {
    requireFfmpeg();
    $path = generateClip('media server.mkv', '-r', '60');
    ServiceConnection::factory()->mediaServer()->create();
    Saloon::fake([
        GetVirtualFolders::class => MockResponse::make([['Locations' => [File::dirname($path)]]]),
        ReportUpdatedMedia::class => MockResponse::make(status: 204),
    ]);

    runConversion(Conversion::factory()->create(['path' => $path]));

    Saloon::assertSent(fn (Request $request, Response $response): bool => $response->getPendingRequest()->body()?->all() === ['Updates' => [
        ['Path' => $path, 'UpdateType' => 'Deleted'],
        ['Path' => Storage::path('media server.mp4'), 'UpdateType' => 'Created'],
    ]]);

    $this->assertDatabaseEmpty('uploads');
})->group('ffmpeg');

test('still marks the conversion done when the post-replace arr rescan fails', function () {
    requireFfmpeg();
    $radarr = ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_version' => 'v3']);
    Saloon::fake([
        TriggerCommand::class => MockResponse::make(status: 500),
    ]);
    $path = generateClip('rescan fail.mkv', '-r', '60');

    $conversion = runConversion(Conversion::factory()->create([
        'path' => $path,
        'arr_connection_id' => $radarr->id,
        'arr_entity_id' => 16,
    ]));

    expect($conversion->status)->toBe(ConversionStatus::Done)
        ->and($conversion->error)->toBeNull();
    Storage::assertExists('rescan fail.mp4');
})->group('ffmpeg');

test('keeps the original in the recycle bin when that setting is on', function () {
    requireFfmpeg();
    Setting::write(ProcessConversion::RECYCLE_BIN_SETTING, 'enabled');
    $path = generateClip('movie.mkv', '-r', '60');

    $conversion = runConversion(Conversion::factory()->create(['path' => $path]));

    expect($conversion->recycled_path)->toEndWith('/movie.mkv')
        ->and($conversion->recycled_path)->toContain('/.cidarr-recycle/');
    Storage::assertExists('movie.mp4');
})->group('ffmpeg');

test('stops ffmpeg and keeps the original when cancelled while converting', function () {
    requireFfmpeg();
    $path = generateClip('movie.mkv', '-r', '60');

    $conversion = runConversion(Conversion::factory()->create(['path' => $path, 'cancel_requested' => true]));

    expect($conversion->status)->toBe(ConversionStatus::Cancelled);
    Storage::assertExists('movie.mkv');
    Storage::assertMissing('movie.mp4');
    Storage::assertMissing('.movie.mp4.partial');
})->group('ffmpeg');

test('does not continue on the processor when cancelled while the graphics card converts', function () {
    requireFfmpeg();
    new EncodingSettings(hardwareEncoder: 'vaapi:/dev/dri/missing')->save();
    Profile::query()->where('is_default', true)->sole()->update(['smart_quality' => false]);
    $path = generateClip('movie.mkv', '-r', '60');

    $conversion = runConversion(Conversion::factory()->create(['path' => $path, 'cancel_requested' => true]));

    expect($conversion->status)->toBe(ConversionStatus::Cancelled)
        ->and($conversion->command)->toContain('h264_vaapi');
    Storage::assertExists('movie.mkv');
    Storage::assertMissing('movie.mp4');
})->group('ffmpeg');

test('fails before running ffmpeg when the replacement path already exists', function () {
    requireFfmpeg();
    $path = generateClip('movie.mkv', '-r', '60');
    Storage::put('movie.mp4', 'existing');

    $conversion = runConversion(Conversion::factory()->create(['path' => $path]));

    expect($conversion->status)->toBe(ConversionStatus::Failed)
        ->and($conversion->error)->toContain('already exists')
        ->and($conversion->started_at)->toBeNull();
    Storage::assertExists('movie.mkv');
    expect(Storage::get('movie.mp4'))->toBe('existing');
    Storage::assertMissing('.movie.mp4.partial');
})->group('ffmpeg');

test('does not start converting if the queued conversion was cancelled during probing', function () {
    Storage::put('movie.mkv', '');
    $conversion = Conversion::factory()->create(['path' => Storage::path('movie.mkv')]);
    $probe = collect(probeFixture('library/h264-aac-mkv'))->toJson();

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => function () use ($conversion, $probe) {
            $conversion->finish(ConversionStatus::Cancelled);

            return Process::result(output: $probe);
        },
        "'findmnt'*" => Process::result(output: Storage::path('')."\n"),
    ]);

    $fresh = runConversion($conversion);

    expect($fresh->status)->toBe(ConversionStatus::Cancelled)
        ->and($fresh->started_at)->toBeNull();
    Storage::assertMissing('movie.mp4');
});

test('skips a file that already plays everywhere', function () {
    requireFfmpeg();
    $path = generateClip('movie.mp4', '-ac', '2', '-movflags', '+faststart');

    $conversion = runConversion(Conversion::factory()->create(['path' => $path]));

    expect($conversion->status)->toBe(ConversionStatus::Skipped);
    Storage::assertExists('movie.mp4');
})->group('ffmpeg');

test('fails with the reason when the file can not be read', function () {
    $conversion = runConversion(Conversion::factory()->create(['path' => Storage::path('gone.mkv')]));

    expect($conversion->status)->toBe(ConversionStatus::Failed)
        ->and($conversion->error)->toContain('gone.mkv');
})->group('ffmpeg');

test('shows in Events which conversion a message is about', function () {
    $conversion = Conversion::factory()->create(['path' => Storage::path('gone.mkv')]);

    $this->artisan('cidarr:process-conversion', ['conversion' => $conversion->id])->assertSuccessful();

    expect(SystemEvent::query()->sole()->context)->toMatchArray(['conversion' => $conversion->id]);
});

test('stops ffmpeg, deletes the partial file and requeues when interrupted', function () {
    requireFfmpeg();
    $path = generateClip('movie.mkv', '-r', '60');
    $conversion = Conversion::factory()->create(['path' => $path]);
    $interrupted = false;

    /** @var (Closure(): void)|null $stopFfmpeg */
    $stopFfmpeg = null;

    Conversion::updated(function (Conversion $updated) use ($conversion, &$interrupted, &$stopFfmpeg): void {
        if (! $interrupted && $updated->is($conversion) && $updated->seconds_done !== null) {
            $interrupted = true;

            if ($stopFfmpeg !== null) {
                $stopFfmpeg();
            }
        }
    });

    app(ProcessConversion::class)->handle(
        $conversion,
        isInterrupted: static function () use (&$interrupted): bool {
            return $interrupted;
        },
        onStart: static function (?Closure $stop) use (&$stopFfmpeg): void {
            $stopFfmpeg = $stop;
        },
    );

    $fresh = $conversion->fresh();

    expect($interrupted)->toBeTrue()
        ->and($fresh?->status)->toBe(ConversionStatus::Queued)
        ->and($fresh?->steps)->toBeNull()
        ->and($fresh?->command)->toBeNull()
        ->and($fresh?->started_at)->toBeNull();
    Storage::assertExists('movie.mkv');
    Storage::assertMissing('movie.mp4');
    Storage::assertMissing('.movie.mp4.partial');
})->group('ffmpeg');

test('requeues a paused conversion and cleans up when the encoder shuts down', function () {
    requireFfmpeg();
    $conversion = Conversion::factory()->create(['path' => generateClip('movie.mkv', '-r', '60')]);
    new QueueSettings(paused: true)->save();
    $interrupted = false;

    /** @var (Closure(): void)|null $stopFfmpeg */
    $stopFfmpeg = null;

    Conversion::updated(function (Conversion $updated) use (&$interrupted, &$stopFfmpeg): void {
        if ($updated->paused_at !== null && ! $interrupted) {
            $interrupted = true;
            $stopFfmpeg?->__invoke();
        }
    });

    app(ProcessConversion::class)->handle(
        $conversion,
        isInterrupted: static function () use (&$interrupted): bool {
            return $interrupted;
        },
        onStart: static function (?Closure $stop) use (&$stopFfmpeg): void {
            $stopFfmpeg = $stop;
        },
    );

    $fresh = $conversion->fresh();

    expect($interrupted)->toBeTrue()
        ->and($fresh?->status)->toBe(ConversionStatus::Queued)
        ->and($fresh?->paused_at)->toBeNull()
        ->and($fresh?->paused_seconds)->toBe(0)
        ->and(QueueSettings::current()->paused)->toBeTrue();
    Storage::assertExists('movie.mkv');
    Storage::assertMissing('.movie.mp4.partial');
})->group('ffmpeg');

test('does not start converting when interrupted during probing', function () {
    Storage::put('movie.mkv', '');
    $conversion = Conversion::factory()->create(['path' => Storage::path('movie.mkv')]);
    $probe = collect(probeFixture('library/h264-aac-mkv'))->toJson();
    $interrupted = false;

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => function () use (&$interrupted, $probe) {
            $interrupted = true;

            return Process::result(output: $probe);
        },
        "'findmnt'*" => Process::result(output: Storage::path('')."\n"),
    ]);

    app(ProcessConversion::class)->handle(
        $conversion,
        isInterrupted: static function () use (&$interrupted): bool {
            return $interrupted;
        },
    );

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Queued)
        ->and($conversion->fresh()?->started_at)->toBeNull();
    Storage::assertMissing('movie.mp4');
});

test('records ffmpeg output on both completed and failed conversions', function () {
    Storage::put('ok.mkv', 'source');
    $sourceProbe = probeFixture('library/h264-aac-mkv');
    $convertedProbe = $sourceProbe;
    data_set($convertedProbe, 'format.format_name', 'mov,mp4,m4a,3gp,3g2,mj2');
    data_set($convertedProbe, 'streams.1.profile', 'LC');
    data_set($convertedProbe, 'streams.2.codec_name', 'mov_text');

    $ffmpegCall = 0;

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::sequence([
            Process::result(output: collect($sourceProbe)->toJson()),
            Process::result(output: collect($convertedProbe)->toJson()),
            Process::result(output: collect($sourceProbe)->toJson()),
        ]),
        "'".config()->string('cidarr.ffmpeg')."'*" => function (PendingProcess $process) use (&$ffmpegCall) {
            $ffmpegCall++;

            if ($ffmpegCall === 1) {
                File::put(collect($process->command)->last(), pack('N', 8).'moov'.pack('N', 8).'mdat');

                return Process::result(output: "progress=end\n", errorOutput: "warning: mild timestamp drift\n");
            }

            return Process::result(errorOutput: "line 1\nError while decoding stream #0:0\n", exitCode: 1);
        },
        "'findmnt'*" => Process::result(output: Storage::path('')."\n"),
    ]);

    $done = runConversion(Conversion::factory()->create(['path' => Storage::path('ok.mkv')]));

    expect($done->status)->toBe(ConversionStatus::Done)
        ->and($done->ffmpeg_output)->toBe('warning: mild timestamp drift');

    Storage::put('broken.mkv', 'source');
    $failed = runConversion(Conversion::factory()->create(['path' => Storage::path('broken.mkv')]));

    expect($failed->status)->toBe(ConversionStatus::Failed)
        ->and($failed->ffmpeg_output)->toBe("line 1\nError while decoding stream #0:0");
});

test('refuses to replace the original if the source file changed while converting', function () {
    Storage::put('movie.mkv', 'original-720p');
    $path = Storage::path('movie.mkv');
    $sourceProbe = probeFixture('library/h264-aac-mkv');
    $convertedProbe = $sourceProbe;
    data_set($convertedProbe, 'format.format_name', 'mov,mp4,m4a,3gp,3g2,mj2');
    data_set($convertedProbe, 'streams.1.profile', 'LC');
    data_set($convertedProbe, 'streams.2.codec_name', 'mov_text');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::sequence([
            Process::result(output: collect($sourceProbe)->toJson()),
            Process::result(output: collect($convertedProbe)->toJson()),
        ]),
        "'".config()->string('cidarr.ffmpeg')."'*" => function (PendingProcess $process) {
            File::put(collect($process->command)->last(), pack('N', 8).'moov'.pack('N', 8).'mdat');
            Storage::put('movie.mkv', 'upgraded-1080p-file');

            return Process::result(output: "progress=end\n");
        },
        "'findmnt'*" => Process::result(output: Storage::path('')."\n"),
    ]);

    $conversion = runConversion(Conversion::factory()->create(['path' => $path]));

    expect($conversion->status)->toBe(ConversionStatus::Failed)
        ->and($conversion->error)->toContain('source file changed')
        ->and(Storage::get('movie.mkv'))->toBe('upgraded-1080p-file');
    Storage::assertMissing('movie.mp4');
    Storage::assertMissing('.movie.mp4.partial');
});

test('updates the linked library media file to matches profile after a successful conversion', function () {
    Storage::put('movie.mkv', 'source');
    $sourcePath = Storage::path('movie.mkv');
    $outputPath = Storage::path('movie.mp4');

    $file = MediaFile::factory()->needsWork()->create([
        'arr_path' => $sourcePath,
        'path' => $sourcePath,
        'planned_steps' => ['Remux to MP4.'],
    ]);

    $sourceProbe = probeFixture('library/h264-aac-mkv');
    $convertedProbe = $sourceProbe;
    data_set($convertedProbe, 'format.format_name', 'mov,mp4,m4a,3gp,3g2,mj2');
    data_set($convertedProbe, 'streams.1.profile', 'LC');
    data_set($convertedProbe, 'streams.2.codec_name', 'mov_text');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::sequence([
            Process::result(output: collect($sourceProbe)->toJson()),
            Process::result(output: collect($convertedProbe)->toJson()),
            Process::result(output: collect($convertedProbe)->toJson()),
        ]),
        "'".config()->string('cidarr.ffmpeg')."'*" => function (PendingProcess $process) {
            File::put(collect($process->command)->last(), pack('N', 8).'moov'.pack('N', 8).'mdat');

            return Process::result(output: "progress=end\n");
        },
        "'findmnt'*" => Process::result(output: Storage::path('')."\n"),
    ]);

    $conversion = runConversion(Conversion::factory()->create([
        'media_file_id' => $file->id,
        'path' => $sourcePath,
    ]));

    $file->refresh();

    expect($conversion->status)->toBe(ConversionStatus::Done)
        ->and($file->status)->toBe(MediaFileStatus::MatchesProfile)
        ->and($file->path)->toBe($outputPath)
        ->and($file->planned_steps)->toBe([])
        ->and($file->media_info)->toBeArray()->not->toBeEmpty()
        ->and($file->analysed_at)->not->toBeNull();
});

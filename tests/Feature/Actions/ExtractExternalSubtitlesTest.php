<?php

use App\Actions\ExtractExternalSubtitles;
use App\Actions\PlanExternalSubtitles;
use App\Data\Disposition;
use App\Data\PlaybackProfile;
use App\Data\SubtitleStream;
use App\Enums\SubtitleMode;
use App\Exceptions\FfmpegFailed;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

test('names external subtitle sidecars using Bazarr and Jellyfin conventions', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'External',
        maxLongSide: $universal->maxLongSide,
        maxShortSide: $universal->maxShortSide,
        maxFrameRate: $universal->maxFrameRate,
        maxLevel: $universal->maxLevel,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: $universal->videoPreset,
        videoCrf: $universal->videoCrf,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        subtitleMode: SubtitleMode::External,
    );

    $streams = collect([
        new SubtitleStream(2, 'subrip', 'en', null, new Disposition(default: true)),
        new SubtitleStream(3, 'mov_text', 'dut', null, new Disposition(forced: true, hearingImpaired: true)),
        new SubtitleStream(4, 'ass', 'jpn', null, new Disposition),
        new SubtitleStream(5, 'subrip', 'eng', null, new Disposition(default: true)),
        new SubtitleStream(6, 'webvtt', null, null, new Disposition),
        new SubtitleStream(7, 'hdmv_pgs_subtitle', 'eng', null, new Disposition),
    ]);

    $planned = app(PlanExternalSubtitles::class)->handle(
        $streams,
        $profile,
        '/media/.Batman Begins (2005).mp4.partial',
    );

    expect($planned->map(fn ($sub): array => [
        'source' => $sub->source,
        'codec' => $sub->codec,
        'fileName' => $sub->fileName,
    ])->all())->toBe([
        ['source' => 2, 'codec' => 'copy', 'fileName' => 'Batman Begins (2005).eng.default.srt'],
        ['source' => 3, 'codec' => 'subrip', 'fileName' => 'Batman Begins (2005).nld.forced.sdh.srt'],
        ['source' => 4, 'codec' => 'copy', 'fileName' => 'Batman Begins (2005).jpn.ass'],
        ['source' => 5, 'codec' => 'copy', 'fileName' => 'Batman Begins (2005).eng.default.2.srt'],
        ['source' => 6, 'codec' => 'copy', 'fileName' => 'Batman Begins (2005).vtt'],
    ]);
});

test('extracts all planned subtitles in a single ffmpeg pass and picks unused target names', function () {
    Storage::fake();
    Storage::put('Movie.eng.srt', 'existing bazarr subtitle');

    $recordedCommand = null;

    Process::fake([
        '*' => function (PendingProcess $process) use (&$recordedCommand) {
            $recordedCommand = $process->command;

            foreach ($process->command as $argument) {
                if (is_string($argument) && str_ends_with($argument, '.partial')) {
                    File::put($argument, 'extracted subtitle');
                }
            }

            return Process::result();
        },
    ]);

    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'External',
        maxLongSide: $universal->maxLongSide,
        maxShortSide: $universal->maxShortSide,
        maxFrameRate: $universal->maxFrameRate,
        maxLevel: $universal->maxLevel,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: $universal->videoPreset,
        videoCrf: $universal->videoCrf,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        subtitleMode: SubtitleMode::External,
    );

    $planned = app(PlanExternalSubtitles::class)->handle(
        collect([
            new SubtitleStream(2, 'subrip', 'eng', null, new Disposition),
            new SubtitleStream(3, 'ass', 'jpn', null, new Disposition),
        ]),
        $profile,
        Storage::path('Movie.mp4'),
    );

    $extractor = app(ExtractExternalSubtitles::class);
    $extracted = $extractor->handle(Storage::path('Movie.mkv'), Storage::path(''), $planned);
    $placed = $extractor->place($extracted, Storage::path(''));

    expect($recordedCommand)->toContain('-vn', '-an', '-map', '0:2', '0:3')
        ->and($placed)->toBe([
            Storage::path('Movie.eng.2.srt'),
            Storage::path('Movie.jpn.ass'),
        ])
        ->and(Storage::get('Movie.eng.srt'))->toBe('existing bazarr subtitle')
        ->and(Storage::get('Movie.eng.2.srt'))->toBe('extracted subtitle')
        ->and(Storage::get('Movie.jpn.ass'))->toBe('extracted subtitle');
});

test('cleans up partial sidecar files when extraction fails', function () {
    Storage::fake();

    Process::fake([
        '*' => function (PendingProcess $process) {
            foreach ($process->command as $argument) {
                if (is_string($argument) && str_ends_with($argument, '.partial')) {
                    File::put($argument, 'partial');
                }
            }

            return Process::result(errorOutput: 'subtitle mux error', exitCode: 1);
        },
    ]);

    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'External',
        maxLongSide: $universal->maxLongSide,
        maxShortSide: $universal->maxShortSide,
        maxFrameRate: $universal->maxFrameRate,
        maxLevel: $universal->maxLevel,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: $universal->videoPreset,
        videoCrf: $universal->videoCrf,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        subtitleMode: SubtitleMode::External,
    );

    $planned = app(PlanExternalSubtitles::class)->handle(
        collect([new SubtitleStream(2, 'subrip', 'eng', null, new Disposition)]),
        $profile,
        Storage::path('Movie.mp4'),
    );

    expect(fn () => app(ExtractExternalSubtitles::class)->handle(Storage::path('Movie.mkv'), Storage::path(''), $planned))
        ->toThrow(FfmpegFailed::class)
        ->and(File::exists(Storage::path('.Movie.eng.srt.partial')))->toBeFalse();
});

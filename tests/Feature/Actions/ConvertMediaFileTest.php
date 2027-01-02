<?php

use App\Actions\AnalyseMediaFile;
use App\Actions\ConvertMediaFile;
use App\Actions\FindOptimalCrf;
use App\Data\ConversionProgress;
use App\Data\EncodingSettings;
use App\Data\FfmpegCommand;
use App\Data\PlaybackProfile;
use App\Enums\HdrMode;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;
use App\Models\Profile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

pest()->group('ffmpeg');

beforeEach(function () {
    Storage::fake();

    if (! is_executable(config()->string('cidarr.ffmpeg')) || ! is_executable(config()->string('cidarr.ffprobe'))) {
        $this->markTestSkipped('ffmpeg is not installed');
    }
});

test('keeps chapters, normalizes language tags and leaves non-default mp4 subtitles turned off', function () {
    Storage::put('sub-normal.srt', "1\n00:00:00,000 --> 00:00:01,000\nBonjour\n");
    Storage::put('sub-forced.srt', "1\n00:00:00,000 --> 00:00:01,000\nSign\n");
    Storage::put('chapters.txt', ";FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=500\ntitle=Intro\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=500\nEND=1000\ntitle=Part 2\n");

    $input = Storage::path('source.mkv');
    $output = Storage::path('converted.mp4');

    Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=25',
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
        '-i', Storage::path('sub-normal.srt'),
        '-i', Storage::path('sub-forced.srt'),
        '-i', Storage::path('chapters.txt'),
        '-map', '0:v', '-map', '1:a', '-map', '2:s', '-map', '3:s',
        '-map_chapters', '4',
        '-t', '1',
        '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
        '-c:a', 'aac', '-metadata:s:a:0', 'language=dut',
        '-c:s', 'subrip',
        '-metadata:s:s:0', 'language=fre', '-disposition:s:0', '0',
        '-metadata:s:s:1', 'language=en', '-disposition:s:1', 'forced',
        $input,
    ])->throw();

    $analyser = app(AnalyseMediaFile::class);
    $converter = app(ConvertMediaFile::class);
    $profile = PlaybackProfile::universal();

    $source = $analyser->handle($input);
    $command = $converter->plan($source, $profile, $input, $output);
    $converter->handle($source, $profile, $command, $output);

    $converted = $analyser->handle($output);

    expect($converted->chapterCount)->toBe(2)
        ->and($converted->audioStreams[0]->language)->toBe('nld')
        ->and($converted->subtitleStreams)->toHaveCount(2)
        ->and($converted->subtitleStreams[0]->language)->toBe('fra')
        ->and($converted->subtitleStreams[0]->disposition->default)->toBeFalse()
        ->and($converted->subtitleStreams[0]->disposition->forced)->toBeFalse()
        ->and($converted->subtitleStreams[1]->language)->toBe('eng')
        ->and($converted->subtitleStreams[1]->disposition->forced)->toBeTrue()
        ->and($converted->subtitleStreams[1]->disposition->default)->toBeFalse();
});

test('keeps a subtitle track enabled in mp4 when it was explicitly marked as default', function () {
    Storage::put('sub-default.srt', "1\n00:00:00,000 --> 00:00:01,000\nHello\n");

    $input = Storage::path('source-default.mkv');
    $output = Storage::path('converted-default.mp4');

    Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=25',
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
        '-i', Storage::path('sub-default.srt'),
        '-map', '0:v', '-map', '1:a', '-map', '2:s',
        '-t', '1',
        '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
        '-c:a', 'aac',
        '-c:s', 'subrip', '-metadata:s:s:0', 'language=eng', '-disposition:s:0', 'default',
        $input,
    ])->throw();

    $analyser = app(AnalyseMediaFile::class);
    $converter = app(ConvertMediaFile::class);
    $profile = PlaybackProfile::universal();

    $source = $analyser->handle($input);
    $command = $converter->plan($source, $profile, $input, $output);
    $converter->handle($source, $profile, $command, $output);

    $converted = $analyser->handle($output);

    expect($converted->subtitleStreams)->toHaveCount(1)
        ->and($converted->subtitleStreams[0]->disposition->default)->toBeTrue();
});

test('names a stereo track made from surround audio Stereo instead of after its source', function () {
    $input = Storage::path('source-surround.mkv');
    $output = Storage::path('converted-surround.mp4');

    Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=25',
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
        '-map', '0:v', '-map', '1:a',
        '-t', '1',
        '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
        '-c:a', 'ac3', '-ac', '6', '-metadata:s:a:0', 'title=Dolby Digital 5.1',
        $input,
    ])->throw();

    $analyser = app(AnalyseMediaFile::class);
    $converter = app(ConvertMediaFile::class);
    $profile = PlaybackProfile::universal();

    $source = $analyser->handle($input);
    $command = $converter->plan($source, $profile, $input, $output);
    $converter->handle($source, $profile, $command, $output);

    expect($analyser->handle($output)->audioStreams->pluck('title')->all())->toBe(['Stereo', 'Dolby Digital 5.1']);
});

test('extracts kept text subtitles as Bazarr-named external sidecars and removes them from the container', function () {
    Storage::put('sub-en.srt', "1\n00:00:00,000 --> 00:00:01,000\nHello world\n");
    Storage::put('sub-fr.srt', "1\n00:00:00,000 --> 00:00:01,000\nBonjour\n");

    $input = Storage::path('Batman Begins (2005).mkv');
    $output = Storage::path('Batman Begins (2005).mp4');

    Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=25',
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
        '-i', Storage::path('sub-en.srt'),
        '-i', Storage::path('sub-fr.srt'),
        '-map', '0:v', '-map', '1:a', '-map', '2:s', '-map', '3:s',
        '-t', '1',
        '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
        '-c:a', 'aac',
        '-c:s', 'subrip',
        '-metadata:s:s:0', 'language=en', '-disposition:s:0', 'forced+hearing_impaired',
        '-metadata:s:s:1', 'language=fre', '-disposition:s:1', '0',
        $input,
    ])->throw();

    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'External English',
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
        subtitleLanguageMode: SubtitleLanguageMode::Keep,
        subtitleLanguages: ['eng'],
    );

    $analyser = app(AnalyseMediaFile::class);
    $converter = app(ConvertMediaFile::class);

    $source = $analyser->handle($input);
    $command = $converter->plan($source, $profile, $input, $output);
    $converter->handle($source, $profile, $command, $output);

    $converted = $analyser->handle($output);

    expect($converted->subtitleStreams)->toHaveCount(0)
        ->and(Storage::exists('Batman Begins (2005).eng.forced.sdh.srt'))->toBeTrue()
        ->and(Storage::get('Batman Begins (2005).eng.forced.sdh.srt'))->toContain('Hello world')
        ->and(Storage::exists('Batman Begins (2005).fra.srt'))->toBeFalse();
});

test('remuxes HEVC MKV into MP4 with hvc1 tag and passes verification under an H.265 profile', function () {
    $input = Storage::path('hevc-source.mkv');
    $output = Storage::path('hevc-output.mp4');

    Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=25',
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
        '-t', '1',
        '-c:v', 'libx265', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p10le',
        '-c:a', 'aac',
        $input,
    ])->throw();

    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'Modern HEVC',
        maxLongSide: 3840,
        maxShortSide: 2160,
        maxFrameRate: 60.0,
        maxLevel: 52,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: 'ultrafast',
        videoCrf: 24,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        videoCodec: VideoCodec::H264OrHevc,
        hdrMode: HdrMode::Keep,
    );

    $analyser = app(AnalyseMediaFile::class);
    $converter = app(ConvertMediaFile::class);

    $source = $analyser->handle($input);
    $command = $converter->plan($source, $profile, $input, $output);
    $converter->handle($source, $profile, $command, $output);

    $converted = $analyser->handle($output);

    expect($converted->primaryVideo()?->codec)->toBe('hevc')
        ->and($converted->primaryVideo()?->codecTag)->toBe('hvc1')
        ->and($converted->primaryVideo()?->bitDepth)->toBe(10);
});

test('measures real VMAF samples with jellyfin-ffmpeg and picks an optimal CRF', function () {
    $input = Storage::path('smart-source.mkv');
    $output = Storage::path('smart-output.mp4');

    Process::run([
        config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=25',
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
        '-t', '4',
        '-c:v', 'libx265', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
        '-c:a', 'aac',
        $input,
    ])->throw();

    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'Smart Test',
        maxLongSide: $universal->maxLongSide,
        maxShortSide: $universal->maxShortSide,
        maxFrameRate: $universal->maxFrameRate,
        maxLevel: $universal->maxLevel,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: 'ultrafast',
        videoCrf: 22,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        smartQuality: true,
        smartQualityTarget: 93,
    );

    $source = app(AnalyseMediaFile::class)->handle($input);
    $command = app(ConvertMediaFile::class)->plan($source, $profile, $input, $output);
    $result = app(FindOptimalCrf::class)->handle($source, $profile, $command, Storage::path(''), sampleCount: 1, sampleDuration: 2, minDuration: 2);

    expect($result->usedFallback)->toBeFalse()
        ->and($result->crf)->toBeGreaterThanOrEqual(16)
        ->and($result->crf)->toBeLessThanOrEqual(30)
        ->and($result->vmaf)->toBeGreaterThan(70.0)
        ->and($result->sampleCount)->toBe(1);
});

test('encodes to the target bitrate in two passes with one progress bar, and removes the statistics', function () {
    $input = generateClip('Film [1080p].mkv', '-t', '8', '-crf', '5');
    $output = Storage::path('Film [1080p].mp4');
    $profile = new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::yify()), ['videoPreset' => 'ultrafast']));
    $converter = app(ConvertMediaFile::class);
    $source = app(AnalyseMediaFile::class)->handle($input);
    $progress = collect();

    $converter->handle($source, $profile, $converter->plan($source, $profile, $input, $output, forceReencode: true), $output, function (ConversionProgress $update) use ($progress): void {
        $progress->push($update->seconds);
    });

    $video = app(AnalyseMediaFile::class)->handle($output)->primaryVideo();

    expect($video?->bitRate)->toEqualWithDelta(750_000, 75_000)
        ->and($progress->all())->toBe($progress->sort()->values()->all())
        ->and($progress->last())->toEqualWithDelta($source->duration, 0.5)
        ->and(Storage::files())->toEqualCanonicalizing(['Film [1080p].mkv', 'Film [1080p].mp4']);
});

test('converts on the processor and says why when the graphics card fails', function (string $builtIn, array $changes) {
    new EncodingSettings(hardwareEncoder: 'vaapi:/dev/dri/missing', hardwareDecoding: true, hardwareFilters: true)->save();
    fakeMountPoints(Storage::path(''));
    $input = generateClip('film.mkv', '-t', '2');
    $profile = new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::{$builtIn}()), ['videoPreset' => 'ultrafast', ...$changes]));
    $converter = app(ConvertMediaFile::class);
    $source = app(AnalyseMediaFile::class)->handle($input);
    $steps = collect();

    $converter->replace(
        $source,
        $profile,
        $converter->plan($source, $profile, $input, Storage::path('film.mp4'), forceReencode: true),
        $input,
        useRecycleBin: false,
        onCommandUpdated: function (FfmpegCommand $command) use (&$steps): void {
            $steps = $command->steps;
        },
    );

    expect(app(AnalyseMediaFile::class)->handle(Storage::path('film.mp4'))->primaryVideo()?->codec)->toBe('h264')
        ->and($steps->first())->not->toContain('VAAPI')
        ->and($steps->last())->toContain('VAAPI encoding failed, so the processor encoded this video instead', '/dev/dri/missing')
        ->and(Storage::allFiles())->toBe(['film.mp4']);
})->with([
    'fixed CRF' => ['universal', ['smartQuality' => false]],
    'per scene' => ['universal', ['perSceneQuality' => true]],
    'target bitrate' => ['yify', []],
]);

test('takes the encoder of the profile over the one for the whole server', function (?string $override, string $codec) {
    new EncodingSettings(hardwareEncoder: 'vaapi:/dev/dri/renderD128')->save();
    $input = generateClip('film.mkv', '-t', '1');
    $profile = Profile::factory()->create(['hardware_encoder' => $override])->toPlaybackProfile();

    $command = app(ConvertMediaFile::class)->plan(app(AnalyseMediaFile::class)->handle($input), $profile, $input, Storage::path('film.mp4'), forceReencode: true);

    expect($command->optionValue('-c:v:0'))->toBe($codec);
})->with([
    'no override' => [null, 'h264_vaapi'],
    'processor' => ['none', 'libx264'],
    'another card' => ['nvenc:0', 'h264_nvenc'],
]);

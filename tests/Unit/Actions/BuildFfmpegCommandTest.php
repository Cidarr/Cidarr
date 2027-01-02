<?php

use App\Actions\BuildFfmpegCommand;
use App\Actions\CheckPlaybackCompatibility;
use App\Actions\ParseFfprobeOutput;
use App\Actions\PickMainAudioTracks;
use App\Actions\PlanAudioTracks;
use App\Actions\PlanSubtitleTracks;
use App\Actions\PlanVideoTrack;
use App\Data\FfmpegCommand;
use App\Data\HardwareEncoder;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use App\Enums\HardwareAcceleration;
use App\Enums\HardwareFilters;
use App\Enums\HdrMode;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

function buildCommand(MediaInfo $info): FfmpegCommand
{
    return new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle($info, PlaybackProfile::universal(), 'in.mkv', 'out.mp4');
}

function option(FfmpegCommand $command, string $name): ?string
{
    $position = $command->arguments->search($name);

    return $position === false ? null : $command->arguments->get($position + 1);
}

test('matches the recorded command for every fixture', function (string $fixture) {
    $golden = dirname(__DIR__, 2)."/Fixtures/commands/{$fixture}.txt";
    $files = new Filesystem;

    $command = buildCommand(mediaInfoFixture($fixture));

    $actual = $command->steps->map(fn (string $step): string => "# {$step}")->concat($command->arguments)->join("\n")."\n";

    if (! $files->exists($golden)) {
        $files->ensureDirectoryExists(dirname($golden));
        $files->put($golden, $actual);
        $this->markTestIncomplete("Recorded a new golden file for {$fixture}; review it and run the test again.");
    }

    expect($actual)->toBe($files->get($golden));
})->with(fn (): array => collect(new Filesystem()->glob(dirname(__DIR__, 2).'/Fixtures/probes/*/*.json'))
    ->map(fn (string $path): string => Str::of($path)->beforeLast('.json')->explode('/')->take(-2)->implode('/'))
    ->reject(fn (string $fixture): bool => mediaInfoFixture($fixture)->primaryVideo() === null)
    ->values()
    ->all());

test('replaces the title of a converted track when it names a format', function (string $codec, int $channels, string $title, string $expected) {
    $command = buildCommand(mediaInfoWithStreams([compliantVideo(), audioTrack($codec, $channels, ['title' => $title])]));

    expect($command->arguments->filter(fn (string $argument): bool => Str::startsWith($argument, 'title='))->last())->toBe("title={$expected}");
})->with([
    'codec and channels' => ['truehd', 8, 'TrueHD Atmos 7.1', 'AC-3 5.1'],
    'codec without channels' => ['dts', 6, 'DTS-HD Master Audio', 'AC-3 5.1'],
    'channels without codec' => ['dts', 6, 'Surround 7.1', 'AC-3 5.1'],
    'codec joined to channels' => ['dts', 6, 'DTSHDMA5.1', 'AC-3 5.1'],
    'bitrate only' => ['dts', 6, '1509 kbps', 'AC-3 5.1'],
    'format after other words' => ['dts', 6, 'English (DTS)', 'AC-3 5.1'],
    'stereo' => ['flac', 2, 'FLAC 2.0', 'Stereo'],
    'mono' => ['flac', 1, 'FLAC 1.0', 'Mono'],
    'no format' => ['dts', 6, 'Isolated Score', 'Isolated Score'],
    'format letters inside a name' => ['dts', 6, 'Isaac Hayes', 'Isaac Hayes'],
    'commentary, which is recognised by its title' => ['dts', 2, 'Director commentary (DTS 2.0)', 'Director commentary (DTS 2.0)'],
]);

test('keeps the title of a track it copies', function () {
    $command = buildCommand(mediaInfoWithStreams([compliantVideo(), audioTrack('eac3', 6, ['title' => 'DD+ Atmos 5.1'])]));

    expect(option($command, '-c:a:1'))->toBe('copy')
        ->and(option($command, '-metadata:s:a:1'))->toBe('handler_name=DD+ Atmos 5.1');
});

test('numbers every track option by its output position, after dropped tracks are skipped', function () {
    $command = buildCommand(mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('eac3', 6, disposition: ['default' => 1]),
        ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle'],
        ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'disposition' => ['forced' => 1]],
    ]));

    expect($command->arguments->filter(fn (string $argument): bool => Str::startsWith($argument, '0:'))->values()->all())->toBe(['0:0', '0:1', '0:1', '0:3'])
        ->and(option($command, '-c:a:0'))->toBe('aac')
        ->and(option($command, '-c:a:1'))->toBe('copy')
        ->and(option($command, '-c:s:0'))->toBe('mov_text')
        ->and(option($command, '-disposition:s:0'))->toBe('forced')
        ->and($command->arguments->contains('-c:s:1'))->toBeFalse()
        ->and($command->steps->all())->toContain("Drop subtitle #2 (PGS): MP4 can't hold image subtitles.");
});

test('promotes an existing AAC stereo track to default and demotes the surround track', function () {
    $command = buildCommand(mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('eac3', 6, disposition: ['default' => 1]),
        audioTrack('aac', 2),
    ]));

    expect($command->arguments->filter(fn (string $argument): bool => Str::startsWith($argument, '0:'))->values()->all())->toBe(['0:0', '0:2', '0:1'])
        ->and(option($command, '-c:a:0'))->toBe('copy')
        ->and(option($command, '-disposition:a:0'))->toBe('default')
        ->and(option($command, '-c:a:1'))->toBe('copy')
        ->and(option($command, '-disposition:a:1'))->toBe('0');
});

test('makes an AAC stereo track next to a surround main track and converts unsupported audio codecs', function () {
    $command = buildCommand(mediaInfoWithStreams([
        compliantVideo(),
        [...audioTrack('truehd', 8), 'sample_rate' => '96000'],
        audioTrack('dts', 2, ['title' => 'Commentary'], ['comment' => 1]),
    ]));

    expect($command->arguments->filter(fn (string $argument): bool => Str::startsWith($argument, '0:'))->values()->all())->toBe(['0:0', '0:1', '0:1', '0:2'])
        ->and(option($command, '-c:a:0'))->toBe('aac')
        ->and(option($command, '-ac:a:0'))->toBe('2')
        ->and(option($command, '-ar:a:0'))->toBe('48000')
        ->and(option($command, '-metadata:s:a:0'))->toBe('handler_name=Stereo')
        ->and(option($command, '-disposition:a:0'))->toBe('default')
        ->and(option($command, '-c:a:1'))->toBe('ac3')
        ->and(option($command, '-ac:a:1'))->toBe('6')
        ->and(option($command, '-b:a:1'))->toBe('640k')
        ->and(option($command, '-c:a:2'))->toBe('aac')
        ->and(option($command, '-disposition:a:2'))->toBe('comment');
});

test('caps peaks by the output size, whatever the source bitrate', function (array $video, string $maxrate, string $level) {
    $universal = PlaybackProfile::universal();
    $capped = new PlaybackProfile(
        name: 'Capped Universal',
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
        limitMaxBitrate: true,
    );

    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(mediaInfoWithStreams([compliantVideo(['codec_name' => 'hevc', ...$video])]), $capped, 'in.mkv', 'out.mp4');

    expect(option($command, '-maxrate:v:0'))->toBe($maxrate)
        ->and(option($command, '-level:v:0'))->toBe($level);
})->with([
    'lean 1080p source' => [['bit_rate' => '800000'], '6000k', '4'],
    'high-bitrate 4K scaled to 1080p' => [['width' => 3840, 'height' => 2160, 'bit_rate' => '40000000'], '6000k', '4'],
    '720p' => [['width' => 1280, 'height' => 720], '3000k', '3.1'],
    'DVD' => [['width' => 720, 'height' => 576], '1500k', '3'],
]);

test('resizes to fit 1920×1080 in either orientation, keeping even sizes', function (array $video, string $filter) {
    $command = buildCommand(mediaInfoWithStreams([compliantVideo(['codec_name' => 'hevc', ...$video])]));

    expect(option($command, '-filter:v:0'))->toBe($filter);
})->with([
    '4K landscape' => [['width' => 3840, 'height' => 2160], 'scale=1920:1080,format=yuv420p'],
    '4K scope' => [['width' => 3840, 'height' => 1606], 'scale=1920:804,format=yuv420p'],
    '4K portrait' => [['width' => 2160, 'height' => 3840], 'scale=1080:1920,format=yuv420p'],
    'anamorphic DVD' => [['width' => 720, 'height' => 576, 'sample_aspect_ratio' => '64:45'], 'scale=1024:576,setsar=1,format=yuv420p'],
    'already fits' => [['width' => 1280, 'height' => 720], 'format=yuv420p'],
]);

test('sizes rotated phone video by how it is shown, not how it is stored', function (int $rotation, string $filter) {
    $info = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'phone.mov', 'format_name' => 'mov,mp4,m4a,3gp,3g2,mj2'],
        'streams' => [['index' => 0, ...compliantVideo([
            'codec_name' => 'hevc', 'width' => 3840, 'height' => 2160,
            'side_data_list' => [['side_data_type' => 'Display Matrix', 'rotation' => $rotation]],
        ])]],
    ]);

    $command = buildCommand($info);

    expect(option($command, '-filter:v:0'))->toBe($filter);
})->with([
    'held upright' => [-90, 'scale=1080:1920,format=yuv420p'],
    'held sideways' => [0, 'scale=1920:1080,format=yuv420p'],
]);

test('halves frame rates above 30 fps', function (string $frameRate, string $filter) {
    $command = buildCommand(mediaInfoWithStreams([compliantVideo(['avg_frame_rate' => $frameRate])]));

    expect(option($command, '-filter:v:0'))->toBe($filter);
})->with([
    '60 fps' => ['60/1', 'fps=30/1,format=yuv420p'],
    '59.94 fps' => ['60000/1001', 'fps=30000/1001,format=yuv420p'],
    '50 fps' => ['50/1', 'fps=25/1,format=yuv420p'],
    '120 fps' => ['120/1', 'fps=30/1,format=yuv420p'],
]);

test('rewrites the H.264 level in place when level is the only video problem and the stream fits', function (array $video, string $step) {
    $command = buildCommand(mediaInfoWithStreams([
        compliantVideo($video),
        audioTrack('dts', 6, disposition: ['default' => 1]),
    ], format: 'matroska,webm'));

    expect(option($command, '-c:v:0'))->toBe('copy')
        ->and(option($command, '-bsf:v:0'))->toBe('h264_metadata=level=4.1')
        ->and($command->arguments->contains('-filter:v:0'))->toBeFalse()
        ->and($command->steps->first())->toBe($step);
})->with([
    '1080p level 5.1 with 4 refs' => [
        ['level' => 51, 'refs' => 4],
        'Copy video #0 (H.264 1920×1080) and rewrite H.264 level from 5.1 to 4.1.',
    ],
    '720p level 5.0 with 9 refs' => [
        ['width' => 1280, 'height' => 720, 'level' => 50, 'refs' => 9],
        'Copy video #0 (H.264 1280×720) and rewrite H.264 level from 5 to 4.1.',
    ],
]);

test('re-encodes instead of rewriting the H.264 level when the stream does not fit or has another video problem', function (array $video) {
    $command = buildCommand(mediaInfoWithStreams([compliantVideo($video)]));

    expect(option($command, '-c:v:0'))->toBe('libx264')
        ->and($command->arguments->contains('-bsf:v:0'))->toBeFalse();
})->with([
    '1080p with 5 refs' => [['level' => 51, 'refs' => 5]],
    '720p with 10 refs' => [['width' => 1280, 'height' => 720, 'level' => 51, 'refs' => 10]],
    'unknown refs' => [['level' => 51]],
    'zero refs' => [['level' => 51, 'refs' => 0]],
    'unknown frame rate' => [['level' => 51, 'refs' => 4, 'avg_frame_rate' => '0/0']],
    'bitrate above Level 4.1 limit' => [['level' => 51, 'refs' => 4, 'bit_rate' => '55000000']],
    'another video problem (High 10)' => [['profile' => 'High 10', 'pix_fmt' => 'yuv420p10le', 'level' => 51, 'refs' => 4]],
    'another video problem (60 fps)' => [['level' => 42, 'refs' => 1, 'avg_frame_rate' => '60/1']],
]);

test('generates missing timestamps on legacy containers only', function (string $format, bool $expectsGenpts) {
    $command = buildCommand(mediaInfoWithStreams([compliantVideo()], format: $format));

    if ($expectsGenpts) {
        expect(option($command, '-fflags'))->toBe('+genpts')
            ->and($command->arguments->search('-fflags'))->toBeLessThan($command->arguments->search('-i'));
    } else {
        expect($command->arguments->contains('-fflags'))->toBeFalse();
    }
})->with([
    'AVI' => ['avi', true],
    'MPEG-TS' => ['mpegts', true],
    'Matroska' => ['matroska,webm', false],
    'MP4' => ['mov,mp4,m4a,3gp,3g2,mj2', false],
]);

test('strips embedded closed captions without re-encoding and combines with H.264 level rewrite', function (array $video, string $bsf, string $step) {
    $command = buildCommand(mediaInfoWithStreams([compliantVideo($video)]));

    expect(option($command, '-c:v:0'))->toBe('copy')
        ->and(option($command, '-bsf:v:0'))->toBe($bsf)
        ->and($command->arguments->contains('-filter:v:0'))->toBeFalse()
        ->and($command->steps->first())->toBe($step);
})->with([
    'captions only' => [
        ['closed_captions' => 1],
        'filter_units=remove_types=6',
        'Copy video #0 (H.264 1920×1080) and strip embedded closed captions.',
    ],
    'level 5.1 and captions together' => [
        ['level' => 51, 'refs' => 4, 'closed_captions' => 1],
        'h264_metadata=level=4.1,filter_units=remove_types=6',
        'Copy video #0 (H.264 1920×1080), rewrite H.264 level from 5.1 to 4.1 and strip embedded closed captions.',
    ],
]);

test('drops A/53 closed captions when re-encoding a video that carries them', function (array $video, bool $expectsDisable) {
    $command = buildCommand(mediaInfoWithStreams([compliantVideo($video)]));

    expect(option($command, '-c:v:0'))->toBe('libx264')
        ->and($command->arguments->contains('-bsf:v:0'))->toBeFalse()
        ->and(option($command, '-a53cc:v:0'))->toBe($expectsDisable ? '0' : null);
})->with([
    'HEVC with captions' => [['codec_name' => 'hevc', 'closed_captions' => 1], true],
    'H.264 level 5.1 too many refs with captions' => [['level' => 51, 'refs' => 5, 'closed_captions' => 1], true],
    'HEVC without captions' => [['codec_name' => 'hevc'], false],
]);

test('refuses a file without video', function () {
    buildCommand(mediaInfoWithStreams([audioTrack('aac', 2)]));
})->throws(InvalidArgumentException::class);

test('keeps 4K and 60 fps and selects H.264 level 5.2 when encoding for a 4K 60 fps profile', function () {
    $profile = new PlaybackProfile(
        name: '4K 60',
        maxLongSide: 3840,
        maxShortSide: 2160,
        maxFrameRate: 60.0,
        maxLevel: 52,
        videoProfiles: ['High', 'Main', 'Baseline', 'Constrained Baseline'],
        keptAudioCodecs: ['aac', 'ac3', 'eac3'],
        videoPreset: 'slow',
        videoCrf: 20,
        bitrateLadder: [
            ['aboveWidth' => 1920, 'aboveHeight' => 1080, 'maxBitrate' => 18000, 'level' => 51],
            ['aboveWidth' => 1280, 'aboveHeight' => 720, 'maxBitrate' => 6000, 'level' => 40],
            ['aboveWidth' => 720, 'aboveHeight' => 576, 'maxBitrate' => 3000, 'level' => 31],
            ['aboveWidth' => 0, 'aboveHeight' => 0, 'maxBitrate' => 1500, 'level' => 30],
        ],
        stereoBitrate: 160,
        surroundBitrate: 640,
        limitMaxBitrate: true,
    );

    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([
                compliantVideo(['codec_name' => 'hevc', 'width' => 3840, 'height' => 2160, 'avg_frame_rate' => '60/1', 'r_frame_rate' => '60/1']),
                audioTrack('aac', 2, disposition: ['default' => 1]),
            ]),
            $profile,
            'in.mkv',
            'out.mp4',
        );

    expect(option($command, '-c:v:0'))->toBe('libx264')
        ->and(option($command, '-preset:v:0'))->toBe('slow')
        ->and(option($command, '-crf:v:0'))->toBe('20')
        ->and(option($command, '-level:v:0'))->toBe('5.2')
        ->and(option($command, '-maxrate:v:0'))->toBe('18000k')
        ->and(option($command, '-bufsize:v:0'))->toBe('36000k')
        ->and(option($command, '-filter:v:0'))->toBe('format=yuv420p');
});

test('keeps peaks within the H.264 level when the profile has no bitrate limit', function (array $video, bool $perSceneQuality, string $level, string $maxrate, string $bufsize) {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'Uncapped',
        maxLongSide: $universal->maxLongSide,
        maxShortSide: $universal->maxShortSide,
        maxFrameRate: $universal->maxFrameRate,
        maxLevel: $universal->maxLevel,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: 'slow',
        videoCrf: 19,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        limitMaxBitrate: false,
        smartQuality: $perSceneQuality,
        perSceneQuality: $perSceneQuality,
    );

    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([
                compliantVideo(['codec_name' => 'hevc', ...$video]),
                audioTrack('aac', 2, disposition: ['default' => 1]),
            ]),
            $profile,
            'in.mkv',
            'out.mp4',
        );

    expect(option($command, '-c:v:0'))->toBe('libx264')
        ->and(option($command, '-preset:v:0'))->toBe('slow')
        ->and(option($command, '-crf:v:0'))->toBe('19')
        ->and(option($command, '-level:v:0'))->toBe($level)
        ->and(option($command, '-maxrate:v:0'))->toBe($maxrate)
        ->and(option($command, '-bufsize:v:0'))->toBe($bufsize)
        ->and($command->steps->first())->not->toContain('up to');
})->with([
    '1080p' => [[], false, '4', '25000k', '31250k'],
    '1080p per scene, with a smaller buffer so joined scenes stay within the level' => [[], true, '4', '25000k', '12500k'],
    '720p' => [['width' => 1280, 'height' => 720], false, '3.1', '17500k', '17500k'],
]);

test('muxes to MKV without faststart and copies audio, PGS, and ASS subtitles in MKV copy mode', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'MKV Copy',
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
        container: ContainerFormat::Mkv,
        audioMode: AudioMode::Copy,
    );

    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([
                compliantVideo(),
                audioTrack('truehd', 8, disposition: ['default' => 1]),
                ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'tags' => ['language' => 'eng']],
                ['codec_type' => 'subtitle', 'codec_name' => 'ass', 'tags' => ['language' => 'eng']],
                ['codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'eng']],
            ], format: 'mov,mp4,m4a,3gp,3g2,mj2'),
            $profile,
            'in.mp4',
            'out.mkv',
        );

    expect(option($command, '-f'))->toBe('matroska')
        ->and($command->arguments->contains('-movflags'))->toBeFalse()
        ->and(option($command, '-c:a:0'))->toBe('copy')
        ->and(option($command, '-disposition:a:0'))->toBe('default')
        ->and(option($command, '-c:s:0'))->toBe('copy')
        ->and(option($command, '-c:s:1'))->toBe('copy')
        ->and(option($command, '-c:s:2'))->toBe('subrip');
});

test('drops surround, commentary, accessibility, and excluded languages in stereo-only mode', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'English Stereo',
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
        audioMode: AudioMode::StereoOnly,
        dropCommentary: true,
        dropAccessibility: true,
        audioLanguageMode: AudioLanguageMode::Skip,
        audioLanguages: ['fra'],
    );

    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([
                compliantVideo(),
                audioTrack('eac3', 6, ['language' => 'eng'], ['default' => 1]),
                audioTrack('aac', 2, ['language' => 'eng', 'title' => 'Commentary'], ['comment' => 1]),
                audioTrack('aac', 2, ['language' => 'eng', 'title' => 'Audio Description'], ['visual_impaired' => 1]),
                audioTrack('aac', 2, ['language' => 'fre']),
            ]),
            $profile,
            'in.mkv',
            'out.mp4',
        );

    $mapped = $command->arguments->filter(fn (string $argument): bool => Str::startsWith($argument, '0:'))->values()->all();

    expect($mapped)->toBe(['0:0', '0:1'])
        ->and(option($command, '-c:a:0'))->toBe('aac')
        ->and(option($command, '-ac:a:0'))->toBe('2')
        ->and(option($command, '-disposition:a:0'))->toBe('default')
        ->and($command->arguments->contains('-c:a:1'))->toBeFalse();
});

test('keepMainAudioOnly with stereo-only and keep English guarantees a single audio track even with unlabelled stereo and multi-dub fallback', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'Single Track',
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
        audioMode: AudioMode::StereoOnly,
        audioLanguageMode: AudioLanguageMode::Keep,
        audioLanguages: ['eng'],
        keepMainAudioOnly: true,
    );

    $builder = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks);

    $englishMultiStereo = $builder->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('eac3', 6, ['language' => 'eng'], ['default' => 1]),
            audioTrack('ac3', 2, ['language' => 'eng']),
            audioTrack('aac', 2, ['language' => 'eng', 'title' => 'Isolated Score']),
        ]),
        $profile,
        'in.mkv',
        'out.mp4',
    );

    $foreignMultiDub = $builder->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('eac3', 6, ['language' => 'jpn'], ['default' => 1]),
            audioTrack('aac', 2, ['language' => 'fre']),
            audioTrack('aac', 2, ['language' => 'ger']),
        ]),
        $profile,
        'in.mkv',
        'out.mp4',
    );

    expect($englishMultiStereo->arguments->filter(fn (string $arg): bool => Str::startsWith($arg, '0:'))->values()->all())->toBe(['0:0', '0:1'])
        ->and($englishMultiStereo->arguments->contains('-c:a:1'))->toBeFalse()
        ->and($foreignMultiDub->arguments->filter(fn (string $arg): bool => Str::startsWith($arg, '0:'))->values()->all())->toBe(['0:0', '0:1'])
        ->and($foreignMultiDub->arguments->contains('-c:a:1'))->toBeFalse();
});

test('normalizes inconsistent and invalid language tags on audio and subtitle tracks while leaving canonical and untagged tracks alone', function () {
    $command = buildCommand(mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('eac3', 6, ['language' => 'dut'], ['default' => 1]),
        audioTrack('aac', 2, ['language' => 'EN-US']),
        audioTrack('aac', 2, ['language' => '???']),
        audioTrack('aac', 2, ['language' => 'eng']),
        audioTrack('aac', 2, ['language' => 'und']),
        ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'fre']],
        ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'unknown']],
        ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'jpn']],
        ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => []],
    ]));

    $languageMetadata = $command->arguments
        ->sliding(2)
        ->filter(fn ($pair): bool => Str::startsWith($pair->first(), '-metadata:s:') && Str::startsWith($pair->last(), 'language='))
        ->mapWithKeys(fn ($pair): array => [Str::after($pair->first(), '-metadata:s:') => Str::after($pair->last(), 'language=')])
        ->all();

    expect($languageMetadata)->toBe([
        'a:0' => 'nld',
        'a:1' => 'eng',
        'a:2' => 'und',
        'a:3' => 'nld',
        's:0' => 'fra',
        's:1' => 'und',
    ]);
});

test('extracts kept text subtitles as external sidecars and drops unmatched or removed subtitles', function () {
    $universal = PlaybackProfile::universal();
    $externalProfile = new PlaybackProfile(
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

    $builder = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks);

    $command = $builder->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
            ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'eng']],
            ['codec_type' => 'subtitle', 'codec_name' => 'ass', 'tags' => ['language' => 'eng'], 'disposition' => ['forced' => 1]],
            ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'fre']],
            ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'tags' => ['language' => 'eng']],
        ]),
        $externalProfile,
        '/media/Movie.mkv',
        '/media/.Movie.mp4.partial',
    );

    expect($command->trackCount('s'))->toBe(0)
        ->and($command->input)->toBe('/media/Movie.mkv')
        ->and($command->externalSubtitles->pluck('fileName')->all())->toBe([
            'Movie.eng.srt',
            'Movie.eng.forced.ass',
        ])
        ->and($command->steps->all())->toContain(
            'Save subtitle #2 (SRT) to Movie.eng.srt.',
            'Save subtitle #3 (ASS) to Movie.eng.forced.ass.',
            'Drop subtitle #4: Subtitle #4 is in French; it will be dropped.',
            "Drop subtitle #5 (PGS): image subtitles can't be saved as text files.",
        );
});

test('burns forced image subtitle after tonemapping when re-encoding, but never forces re-encode on video copy or MKV embedded', function () {
    $universal = PlaybackProfile::universal();
    $mp4Burn = new PlaybackProfile(
        name: 'MP4 Burn',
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
        burnForcedImageSubtitles: true,
    );
    $mkvBurn = new PlaybackProfile(
        name: 'MKV Burn',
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
        container: ContainerFormat::Mkv,
        burnForcedImageSubtitles: true,
    );

    $builder = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks);

    $hdrWithForcedPgs = mediaInfoWithStreams([
        compliantVideo(['codec_name' => 'hevc', 'pix_fmt' => 'yuv420p10le', 'color_transfer' => 'smpte2084', 'width' => 3840, 'height' => 2160]),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
        ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'tags' => ['language' => 'eng'], 'disposition' => ['forced' => 1]],
    ], 'matroska,webm');

    $copyVideoWithForcedPgs = mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
        ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'tags' => ['language' => 'eng'], 'disposition' => ['forced' => 1]],
    ], 'matroska,webm');

    $burned = $builder->handle($hdrWithForcedPgs, $mp4Burn, 'in.mkv', 'out.mp4');
    $copied = $builder->handle($copyVideoWithForcedPgs, $mp4Burn, 'in.mkv', 'out.mp4');
    $mkv = $builder->handle($hdrWithForcedPgs, $mkvBurn, 'in.mkv', 'out.mkv');

    $filterComplex = option($burned, '-filter_complex');

    expect($filterComplex)->toBe('[0:0]scale=1920:1080,tonemapx=tonemap=bt2390:t=bt709:m=bt709:p=bt709:format=yuv420p[vbase];[0:2]scale=1920:1080,pad=max(1920\\,iw):1080:(ow-iw)/2:0:black@0,crop=1920:1080[sub];[vbase][sub]overlay=eof_action=pass:repeatlast=0[vout]')
        ->and($burned->arguments->contains('[vout]'))->toBeTrue()
        ->and($burned->arguments->contains('-filter:v:0'))->toBeFalse()
        ->and($burned->trackCount('s'))->toBe(0)
        ->and($copied->arguments->contains('-filter_complex'))->toBeFalse()
        ->and(option($copied, '-c:v:0'))->toBe('copy')
        ->and($mkv->arguments->contains('-filter_complex'))->toBeFalse()
        ->and($mkv->trackCount('s'))->toBe(1)
        ->and(option($mkv, '-c:s:0'))->toBe('copy');
});

test('copies HEVC into MP4 with hvc1 or dvh1 tag and copies into MKV untouched', function () {
    $universal = PlaybackProfile::universal();
    $mp4Hevc = new PlaybackProfile(
        name: 'MP4 4K HDR',
        maxLongSide: 3840,
        maxShortSide: 2160,
        maxFrameRate: 60.0,
        maxLevel: 52,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: $universal->videoPreset,
        videoCrf: $universal->videoCrf,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        limitMaxBitrate: true,
        container: ContainerFormat::Mp4,
        videoCodec: VideoCodec::H264OrHevc,
        hdrMode: HdrMode::Keep,
    );
    $mkvHevc = new PlaybackProfile(
        name: 'MKV 4K HDR',
        maxLongSide: 3840,
        maxShortSide: 2160,
        maxFrameRate: 60.0,
        maxLevel: 52,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: $universal->videoPreset,
        videoCrf: $universal->videoCrf,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        container: ContainerFormat::Mkv,
        videoCodec: VideoCodec::H264OrHevc,
        hdrMode: HdrMode::Keep,
    );

    $builder = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks);

    $hdr10Mkv = mediaInfoWithStreams([
        compliantVideo([
            'codec_name' => 'hevc',
            'profile' => 'Main 10',
            'level' => 153,
            'width' => 3840,
            'height' => 2160,
            'pix_fmt' => 'yuv420p10le',
            'color_transfer' => 'smpte2084',
            'color_primaries' => 'bt2020',
            'color_space' => 'bt2020nc',
        ]),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ], 'matroska,webm');

    $dv8Mkv = mediaInfoWithStreams([
        compliantVideo([
            'codec_name' => 'hevc',
            'profile' => 'Main 10',
            'level' => 153,
            'width' => 3840,
            'height' => 2160,
            'pix_fmt' => 'yuv420p10le',
            'color_transfer' => 'smpte2084',
            'color_primaries' => 'bt2020',
            'side_data_list' => [['side_data_type' => 'DOVI configuration record', 'dv_profile' => 8]],
        ]),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ], 'matroska,webm');

    $hdr10Mp4Command = $builder->handle($hdr10Mkv, $mp4Hevc, 'in.mkv', 'out.mp4');
    $dv8Mp4Command = $builder->handle($dv8Mkv, $mp4Hevc, 'in.mkv', 'out.mp4');
    $dv8MkvCommand = $builder->handle($dv8Mkv, $mkvHevc, 'in.mkv', 'out.mkv');

    expect(option($hdr10Mp4Command, '-c:v:0'))->toBe('copy')
        ->and(option($hdr10Mp4Command, '-tag:v:0'))->toBe('hvc1')
        ->and($hdr10Mp4Command->arguments->contains('-strict'))->toBeFalse()
        ->and(option($dv8Mp4Command, '-c:v:0'))->toBe('copy')
        ->and(option($dv8Mp4Command, '-tag:v:0'))->toBe('dvh1')
        ->and(option($dv8Mp4Command, '-strict'))->toBe('unofficial')
        ->and(option($dv8MkvCommand, '-c:v:0'))->toBe('copy')
        ->and($dv8MkvCommand->arguments->contains('-tag:v:0'))->toBeFalse()
        ->and($dv8MkvCommand->arguments->contains('-strict'))->toBeFalse();
});

test('encodes to libx265 in 10-bit HDR or 8-bit SDR when HEVC profile must re-encode', function () {
    $universal = PlaybackProfile::universal();
    $hevcOnlyKeepHdr = new PlaybackProfile(
        name: 'HEVC Only HDR',
        maxLongSide: 3840,
        maxShortSide: 2160,
        maxFrameRate: 60.0,
        maxLevel: 52,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: 'slow',
        videoCrf: 24,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        limitMaxBitrate: true,
        container: ContainerFormat::Mp4,
        videoCodec: VideoCodec::Hevc,
        hdrMode: HdrMode::Keep,
    );

    $builder = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks);

    $av1Hdr10 = mediaInfoWithStreams([
        compliantVideo([
            'codec_name' => 'av1',
            'width' => 3840,
            'height' => 2160,
            'pix_fmt' => 'yuv420p10le',
            'color_transfer' => 'smpte2084',
            'color_primaries' => 'bt2020',
            'color_space' => 'bt2020nc',
        ]),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ], 'matroska,webm');

    $h264Sdr = mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ], 'matroska,webm');

    $hdrCommand = $builder->handle($av1Hdr10, $hevcOnlyKeepHdr, 'in.mkv', 'out.mp4');
    $sdrCommand = $builder->handle($h264Sdr, $hevcOnlyKeepHdr, 'in.mkv', 'out.mp4');

    expect(option($hdrCommand, '-c:v:0'))->toBe('libx265')
        ->and(option($hdrCommand, '-preset:v:0'))->toBe('slow')
        ->and(option($hdrCommand, '-crf:v:0'))->toBe('24')
        ->and(option($hdrCommand, '-tag:v:0'))->toBe('hvc1')
        ->and(option($hdrCommand, '-filter:v:0'))->toBe('format=yuv420p10le')
        ->and(option($hdrCommand, '-color_trc:v:0'))->toBe('smpte2084')
        ->and(option($hdrCommand, '-x265-params:v:0'))->toContain('hdr10=1', 'vbv-maxrate=12000')
        ->and(option($sdrCommand, '-c:v:0'))->toBe('libx265')
        ->and(option($sdrCommand, '-filter:v:0'))->toBe('format=yuv420p')
        ->and(option($sdrCommand, '-x265-params:v:0'))->toContain('vbv-maxrate=6000')
        ->and(option($sdrCommand, '-tag:v:0'))->toBe('hvc1');
});

test('encodes SDR video to H.265 in the bit depth of the profile, also with a burned-in subtitle', function (bool $tenBit, string $filter, string $overlay) {
    $profile = new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::spaceSaver()), ['tenBit' => $tenBit, 'burnForcedImageSubtitles' => true]));
    $command = fn (array ...$subtitles): FfmpegCommand => new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(mediaInfoWithStreams([compliantVideo(), audioTrack('aac', 2), ...$subtitles]), $profile, 'in.mkv', 'out.mp4');

    expect(option($command(), '-filter:v:0'))->toBe($filter)
        ->and(option($command(['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'disposition' => ['forced' => 1]]), '-filter_complex'))->toEndWith("{$overlay}[vout]");
})->with([
    '10-bit' => [true, 'format=yuv420p10le', 'overlay=eof_action=pass:repeatlast=0:format=yuv420p10'],
    '8-bit' => [false, 'format=yuv420p', 'overlay=eof_action=pass:repeatlast=0'],
]);

test('keeps H.265 peaks within its level when the profile has no bitrate limit', function (array $video, array $changes, string $expected) {
    $profile = new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::spaceSaver()), $changes));

    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(mediaInfoWithStreams([compliantVideo(['codec_name' => 'vp9', ...$video]), audioTrack('aac', 2)]), $profile, 'in.mkv', 'out.mp4');

    expect(option($command, '-c:v:0'))->toBe('libx265')
        ->and(option($command, '-x265-params:v:0'))->toBe($expected);
})->with([
    '1080p' => [[], [], 'level-idc=41:high-tier=0:vbv-maxrate=20000:vbv-bufsize=20000'],
    '1080p per scene, with a smaller buffer so joined scenes stay within the level' => [[], ['perSceneQuality' => true], 'level-idc=41:high-tier=0:vbv-maxrate=20000:vbv-bufsize=10000'],
    '720p' => [['width' => 1280, 'height' => 720], [], 'level-idc=31:high-tier=0:vbv-maxrate=10000:vbv-bufsize=10000'],
    '4K' => [['width' => 3840, 'height' => 2160], ['maxLongSide' => null, 'maxShortSide' => null], 'level-idc=51:high-tier=0:vbv-maxrate=40000:vbv-bufsize=40000'],
]);

test('encodes to AV1 in 10-bit with the speed and bitrate limit of the profile', function (array $video, array $profile, string $filter, string $options) {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([compliantVideo(['codec_name' => 'vp9', ...$video]), audioTrack('aac', 2)]),
            new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::universal()), ['videoCodec' => VideoCodec::H264OrHevcOrAv1, 'videoCrf' => 30, ...$profile])),
            'in.mkv', 'out.mp4',
        );

    expect(option($command, '-filter:v:0'))->toBe($filter)
        ->and($command->arguments->join(' '))->toContain("-c:v:0 libsvtav1 {$options} -c:a:0");
})->with(function (): array {
    $hdr = ['pix_fmt' => 'yuv420p10le', 'color_transfer' => 'smpte2084', 'color_primaries' => 'bt2020', 'color_space' => 'bt2020nc'];

    return [
        'SDR' => [[], [], 'format=yuv420p10le', '-preset:v:0 6 -crf:v:0 30'],
        'slower' => [[], ['videoPreset' => 'slower'], 'format=yuv420p10le', '-preset:v:0 4 -crf:v:0 30'],
        'bitrate limit' => [[], ['limitMaxBitrate' => true], 'format=yuv420p10le', '-preset:v:0 6 -crf:v:0 30 -maxrate:v:0 6000k -bufsize:v:0 12000k -svtav1-params:v:0 mbr-overshoot-pct=0'],
        'HDR kept' => [$hdr, ['hdrMode' => HdrMode::Keep], 'format=yuv420p10le', '-preset:v:0 6 -crf:v:0 30 -dolbyvision:v:0 0 -color_primaries:v:0 bt2020 -color_trc:v:0 smpte2084 -colorspace:v:0 bt2020nc'],
        'HDR to SDR' => [$hdr, [], 'tonemapx=tonemap=bt2390:t=bt709:m=bt709:p=bt709:format=yuv420p10le', '-preset:v:0 6 -crf:v:0 30'],
    ];
});

test('aims for the bitrate of the output size in two passes, without going above what the source needs', function (array $video, ?string $containerBitRate, string $bitrate, string $peak, string $level) {
    $info = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'in.mkv', 'format_name' => 'matroska,webm', ...($containerBitRate !== null ? ['bit_rate' => $containerBitRate] : [])],
        'streams' => [
            ['index' => 0, ...compliantVideo($video)],
            ['index' => 1, ...audioTrack('aac', 2, disposition: ['default' => 1]), 'bit_rate' => '200000'],
        ],
    ]);

    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle($info, PlaybackProfile::yify(), 'in.mkv', 'out.mp4', forceReencode: true);

    expect(option($command, '-b:v:0'))->toBe($bitrate)
        ->and(option($command, '-maxrate:v:0'))->toBe($peak)
        ->and(option($command, '-level:v:0'))->toBe($level)
        ->and(option($command, '-crf:v:0'))->toBeNull()
        ->and(option($command, '-pass:v:0'))->toBe('2')
        ->and($command->reencodesVideo())->toBeTrue()
        ->and(option($command->firstPass(), '-pass:v:0'))->toBe('1')
        ->and(option($command->firstPass(), '-b:v:0'))->toBe($bitrate)
        ->and($command->firstPass()->arguments->contains('out.mp4'))->toBeFalse();
})->with([
    '1080p' => [['bit_rate' => '20000000'], null, '2250k', '31250k', '4.1'],
    '4K scaled to 1080p' => [['width' => 3840, 'height' => 2160, 'bit_rate' => '40000000'], null, '2250k', '31250k', '4.1'],
    '720p' => [['width' => 1280, 'height' => 720, 'bit_rate' => '20000000'], null, '1150k', '17500k', '3.1'],
    'SD' => [['width' => 640, 'height' => 480, 'bit_rate' => '20000000'], null, '750k', '12500k', '3'],
    'low-bitrate H.264' => [['bit_rate' => '1500000'], null, '1500k', '31250k', '4.1'],
    'low-bitrate H.264 in an MKV without a video bitrate' => [[], '1700000', '1500k', '31250k', '4.1'],
    'low-bitrate H.265, which needs less data than H.264' => [['codec_name' => 'hevc', 'profile' => 'Main', 'bit_rate' => '1200000'], null, '2000k', '31250k', '4.1'],
    'unknown source bitrate' => [[], null, '2250k', '31250k', '4.1'],
]);

test('lets peaks go to twice the target bitrate when the target is high, within what the level allows', function (array $video, string $bitrate, string $peak) {
    $yify = PlaybackProfile::yify();
    $profile = new PlaybackProfile(
        name: 'High target bitrate',
        maxLongSide: null,
        maxShortSide: null,
        maxFrameRate: $yify->maxFrameRate,
        maxLevel: 51,
        videoProfiles: $yify->videoProfiles,
        keptAudioCodecs: $yify->keptAudioCodecs,
        videoPreset: $yify->videoPreset,
        videoCrf: $yify->videoCrf,
        bitrateLadder: collect($yify->bitrateLadder)->map(fn (array $rung): array => [...$rung, 'maxBitrate' => 40_000])->all(),
        stereoBitrate: $yify->stereoBitrate,
        surroundBitrate: $yify->surroundBitrate,
        targetBitrate: true,
    );

    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(mediaInfoWithStreams([compliantVideo([...$video, 'bit_rate' => '90000000'])]), $profile, 'in.mkv', 'out.mp4', forceReencode: true);

    expect(option($command, '-b:v:0'))->toBe($bitrate)
        ->and(option($command, '-maxrate:v:0'))->toBe($peak);
})->with([
    '4K' => [['width' => 3840, 'height' => 2160], '40000k', '80000k'],
    '1080p, limited by Level 4.1' => [[], '40000k', '62500k'],
]);

test('encodes on the graphics card with the options of that card', function (string $encoder, PlaybackProfile $profile, string $codec, array $expected) {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(mediaInfoWithStreams([compliantVideo(['codec_name' => 'vp9']), audioTrack('aac', 2)]), $profile, 'in.mkv', 'out.mp4', hardware: HardwareEncoder::fromString($encoder));

    expect(option($command, '-c:v:0'))->toBe($codec)
        ->and($command->arguments->join(' '))->toContain(...$expected)
        ->and($command->arguments->contains('-crf:v:0'))->toBeFalse()
        ->and($command->isTwoPass())->toBeFalse()
        ->and(option($command->fallback, '-c:v:0'))->toBeIn(['libx264', 'libx265', 'libsvtav1'])
        ->and($command->fallback->arguments->contains('-init_hw_device'))->toBeFalse();
})->with(function (): array {
    $profile = fn (string $builtIn, array $changes = []): PlaybackProfile => new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::{$builtIn}()), $changes));
    $limited = ['limitMaxBitrate' => true];
    $av1 = ['videoCodec' => VideoCodec::Av1, 'videoCrf' => 30];

    return [
        'VAAPI' => ['vaapi:/dev/dri/renderD129', $profile('universal'), 'h264_vaapi', ['vaapi=gpu:/dev/dri/renderD129', 'format=nv12,hwupload', '-rc_mode:v:0 CQP -qp:v:0 22']],
        'VAAPI with a bitrate limit' => ['vaapi:/dev/dri/renderD128', $profile('universal', $limited), 'h264_vaapi', ['-rc_mode:v:0 QVBR -global_quality:v:0 22 -b:v:0 6000k -maxrate:v:0 6000k -bufsize:v:0 12000k']],
        'VAAPI with a target bitrate' => ['vaapi:/dev/dri/renderD128', $profile('yify'), 'h264_vaapi', ['-rc_mode:v:0 VBR -b:v:0 2250k']],
        'Quick Sync' => ['qsv:/dev/dri/renderD128', $profile('spaceSaver'), 'hevc_qsv', ['vaapi=va:/dev/dri/renderD128 -init_hw_device qsv=gpu@va', '-preset:v:0 slow -profile:v:0 main10 -global_quality:v:0 24', '-tag:v:0 hvc1']],
        'Quick Sync with a bitrate limit' => ['qsv:/dev/dri/renderD128', $profile('universal', $limited), 'h264_qsv', ['-level:v:0 40 -global_quality:v:0 22 -b:v:0 5999k -maxrate:v:0 6000k']],
        'VAAPI to AV1' => ['vaapi:/dev/dri/renderD128', $profile('universal', $av1), 'av1_vaapi', ['format=p010,hwupload', '-profile:v:0 main -rc_mode:v:0 CQP -qp:v:0 120']],
        'Quick Sync to AV1' => ['qsv:/dev/dri/renderD128', $profile('universal', $av1), 'av1_qsv', ['format=p010', '-preset:v:0 medium -profile:v:0 main -global_quality:v:0 30']],
        'NVENC to AV1' => ['nvenc:0', $profile('universal', $av1), 'av1_nvenc', ['format=p010', '-preset:v:0 p4 -rc:v:0 vbr -cq:v:0 30 -b:v:0 0']],
        'NVENC' => ['nvenc:0', $profile('universal'), 'h264_nvenc', ['cuda=gpu:0', '-preset:v:0 p4', '-level:v:0 4 -rc:v:0 vbr -cq:v:0 22 -b:v:0 0']],
        'NVENC with a target bitrate' => ['nvenc:0', $profile('yify'), 'h264_nvenc', ['-rc:v:0 vbr -multipass:v:0 fullres -b:v:0 2250k']],
    ];
});

test('keeps HDR in 10-bit on the graphics card', function () {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([compliantVideo(['codec_name' => 'vp9', 'pix_fmt' => 'yuv420p10le', 'color_transfer' => 'smpte2084', 'color_primaries' => 'bt2020', 'color_space' => 'bt2020nc']), audioTrack('aac', 2)]),
            PlaybackProfile::modernTv(), 'in.webm', 'out.mkv', hardware: HardwareEncoder::fromString('vaapi:/dev/dri/renderD128'),
        );

    expect(option($command, '-c:v:0'))->toBe('hevc_vaapi')
        ->and(option($command, '-profile:v:0'))->toBe('main10')
        ->and(option($command, '-filter:v:0'))->toEndWith('format=p010,hwupload')
        ->and(option($command, '-color_trc:v:0'))->toBe('smpte2084');
});

test('uploads the picture to the graphics card after burning in a subtitle', function () {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([
                compliantVideo(['codec_name' => 'vp9']),
                audioTrack('aac', 2, tags: ['language' => 'eng'], disposition: ['default' => 1]),
                ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'disposition' => ['forced' => 1], 'tags' => ['language' => 'eng']],
            ]),
            new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::universal()), ['burnForcedImageSubtitles' => true])),
            'in.mkv', 'out.mp4', hardware: HardwareEncoder::fromString('vaapi:/dev/dri/renderD128'),
        );

    expect(option($command, '-filter_complex'))->toEndWith('overlay=eof_action=pass:repeatlast=0,format=nv12,hwupload[vout]')
        ->and(Str::substrCount((string) option($command, '-filter_complex'), 'hwupload'))->toBe(1);
});

test('leaves the graphics card alone when the video is copied', function () {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(mediaInfoWithStreams([compliantVideo(), audioTrack('dts', 6)]), PlaybackProfile::universal(), 'in.mkv', 'out.mp4', hardware: HardwareEncoder::fromString('vaapi:/dev/dri/renderD128'));

    expect(option($command, '-c:v:0'))->toBe('copy')
        ->and($command->arguments->contains('-init_hw_device'))->toBeFalse()
        ->and($command->fallback)->toBeNull();
});

test('keeps the picture on the graphics card when it also does the filters', function (HardwareAcceleration $acceleration, HardwareFilters $filters, array $video, string $profile, string $filter) {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(mediaInfoWithStreams([compliantVideo(['codec_name' => 'hevc', ...$video]), audioTrack('aac', 2)]), PlaybackProfile::{$profile}(), 'in.mkv', 'out.mp4', forceReencode: true, hardware: new HardwareEncoder($acceleration, '/dev/dri/renderD128', decodes: true, filters: $filters));

    expect(option($command, '-filter:v:0'))->toBe($filter)
        ->and(option($command, '-hwaccel_output_format'))->toBe($filters === HardwareFilters::Cuda ? 'cuda' : 'vaapi')
        ->and($command->fallback->arguments->contains('-hwaccel_output_format'))->toBeFalse()
        ->and(option($command->fallback, '-filter:v:0'))->toMatch('/format=(nv12|p010)(,hwupload)?$/')
        ->and(option($command->fallback->fallback, '-c:v:0'))->toStartWith('libx26');
})->with(function (): array {
    $hdr = ['width' => 3840, 'height' => 2160, 'pix_fmt' => 'yuv420p10le', 'color_transfer' => 'smpte2084', 'color_primaries' => 'bt2020', 'color_space' => 'bt2020nc'];
    $interlaced = ['field_order' => 'tt'];

    return [
        'AMD, HDR to SDR' => [HardwareAcceleration::Vaapi, HardwareFilters::Vulkan, $hdr, 'universal', 'scale_vaapi=w=1920:h=1080:mode=hq:extra_hw_frames=24,hwmap=derive_device=drm,format=drm_prime,libplacebo=tonemapping=bt.2390:peak_detect=0:color_primaries=bt709:color_trc=bt709:colorspace=bt709:range=pc:format=bgra,format=vulkan,hwmap=derive_device=vaapi,format=vaapi,scale_vaapi=format=nv12:out_range=tv'],
        'AMD, HDR kept' => [HardwareAcceleration::Vaapi, HardwareFilters::Vulkan, $hdr, 'modernTv', 'scale_vaapi=format=p010:out_range=tv:mode=hq:extra_hw_frames=24'],
        'AMD, interlaced' => [HardwareAcceleration::Vaapi, HardwareFilters::Vulkan, $interlaced, 'universal', 'deinterlace_vaapi=rate=frame,scale_vaapi=format=nv12:out_range=tv:mode=hq:extra_hw_frames=24'],
        'Intel with VAAPI, HDR to SDR' => [HardwareAcceleration::Vaapi, HardwareFilters::OpenCl, $hdr, 'universal', 'scale_vaapi=w=1920:h=1080:mode=hq:extra_hw_frames=24,hwmap=derive_device=opencl:mode=read,tonemap_opencl=format=nv12:p=bt709:t=bt709:m=bt709:tonemap=bt2390:range=tv,hwmap=derive_device=vaapi:mode=write:reverse=1,format=vaapi'],
        'Quick Sync, HDR to SDR' => [HardwareAcceleration::Qsv, HardwareFilters::OpenCl, $hdr, 'universal', 'scale_vaapi=w=1920:h=1080:mode=hq:extra_hw_frames=24,hwmap=derive_device=opencl:mode=read,tonemap_opencl=format=nv12:p=bt709:t=bt709:m=bt709:tonemap=bt2390:range=tv,hwmap=derive_device=qsv:mode=write:reverse=1:extra_hw_frames=16,format=qsv'],
        'Quick Sync, interlaced' => [HardwareAcceleration::Qsv, HardwareFilters::OpenCl, $interlaced, 'universal', 'deinterlace_vaapi=rate=frame,scale_vaapi=format=nv12:out_range=tv:mode=hq:extra_hw_frames=24,hwmap=derive_device=qsv,format=qsv'],
        'NVENC, HDR to SDR' => [HardwareAcceleration::Nvenc, HardwareFilters::Cuda, $hdr, 'universal', 'scale_cuda=w=1920:h=1080,tonemap_cuda=format=nv12:p=bt709:t=bt709:m=bt709:tonemap=bt2390:range=tv'],
        'NVENC, interlaced' => [HardwareAcceleration::Nvenc, HardwareFilters::Cuda, $interlaced, 'universal', 'bwdif_cuda=mode=send_frame,scale_cuda=format=nv12'],
    ];
});

test('turns a rotated video upright on the graphics card', function (HardwareFilters $filters, int $rotation, string $filter) {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([compliantVideo(['codec_name' => 'vp9', 'side_data_list' => [['side_data_type' => 'Display Matrix', 'rotation' => $rotation]]]), audioTrack('aac', 2)]),
            PlaybackProfile::universal(), 'in.mp4', 'out.mp4',
            hardware: new HardwareEncoder($filters === HardwareFilters::Cuda ? HardwareAcceleration::Nvenc : HardwareAcceleration::Vaapi, '/dev/dri/renderD128', decodes: true, filters: $filters),
        );

    expect(option($command, '-filter:v:0'))->toStartWith($filter)
        ->and(option($command, '-display_rotation'))->toBe('0')
        ->and($command->fallback->arguments->contains('-display_rotation'))->toBeFalse();
})->with([
    'AMD, phone held upright' => [HardwareFilters::Vulkan, -90, 'hwmap=derive_device=drm,format=drm_prime,hwmap=derive_device=vulkan,format=vulkan,transpose_vulkan=dir=clock,hwmap=derive_device=vaapi,format=vaapi,scale_vaapi='],
    'AMD, upside down' => [HardwareFilters::Vulkan, 180, 'hwmap=derive_device=drm,format=drm_prime,hwmap=derive_device=vulkan,format=vulkan,flip_vulkan,'],
    'Intel' => [HardwareFilters::OpenCl, 90, 'transpose_vaapi=dir=cclock,scale_vaapi='],
    'NVENC' => [HardwareFilters::Cuda, -90, 'transpose_cuda=dir=clock,scale_cuda='],
]);

test('keeps the proportions of a burned-in subtitle when the black bars are cropped off', function () {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([
                compliantVideo(['codec_name' => 'vp9', 'width' => 1920, 'height' => 800]),
                audioTrack('aac', 2, tags: ['language' => 'eng'], disposition: ['default' => 1]),
                ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'disposition' => ['forced' => 1], 'tags' => ['language' => 'eng']],
            ]),
            new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::universal()), ['burnForcedImageSubtitles' => true])),
            'in.mkv', 'out.mp4',
        );

    expect(option($command, '-filter_complex'))->toContain('[0:2]scale=1422:800,pad=max(1920\\,iw):800:(ow-iw)/2:0:black@0,crop=1920:800[sub]');
});

test('burns in a subtitle on the graphics card', function (HardwareAcceleration $acceleration, HardwareFilters $filters, string $picture, string $subtitle, string $overlay) {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([
                compliantVideo(['codec_name' => 'vp9']),
                audioTrack('aac', 2, tags: ['language' => 'eng'], disposition: ['default' => 1]),
                ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'disposition' => ['forced' => 1], 'tags' => ['language' => 'eng']],
            ]),
            new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::universal()), ['burnForcedImageSubtitles' => true])),
            'in.mkv', 'out.mp4', hardware: new HardwareEncoder($acceleration, '/dev/dri/renderD128', decodes: true, filters: $filters),
        );

    expect(option($command, '-filter_complex'))->toBe("[0:0]{$picture}[vbase];[0:2]scale=1920:1080,pad=max(1920\\,iw):1080:(ow-iw)/2:0:black@0,crop=1920:1080,{$subtitle}[sub];[vbase][sub]{$overlay}[vout]")
        ->and($command->referenceFilter())->toEndWith('hwdownload,format=nv12,format=yuv420p')->not->toContain('bgra', 'hwmap')
        ->and(option($command->fallback, '-filter_complex'))->toContain('[sub]overlay=');
})->with([
    'AMD' => [HardwareAcceleration::Vaapi, HardwareFilters::Vulkan, 'scale_vaapi=format=nv12:out_range=tv:mode=hq:extra_hw_frames=24,setparams=color_primaries=bt709:color_trc=bt709:colorspace=bt709,hwmap=derive_device=drm,format=drm_prime,libplacebo=range=pc:format=bgra,format=vulkan', 'format=bgra,hwupload=derive_device=vulkan,format=vulkan', 'overlay_vulkan=eof_action=pass:repeatlast=0,hwmap=derive_device=vaapi,format=vaapi,scale_vaapi=format=nv12:out_range=tv'],
    'Intel with VAAPI' => [HardwareAcceleration::Vaapi, HardwareFilters::OpenCl, 'scale_vaapi=format=nv12:out_range=tv:mode=hq:extra_hw_frames=24', 'format=bgra,hwupload=derive_device=vaapi', 'overlay_vaapi=eof_action=pass:repeatlast=0:w=1920:h=1080'],
    'NVENC' => [HardwareAcceleration::Nvenc, HardwareFilters::Cuda, 'scale_cuda=format=yuv420p', 'format=yuva420p,hwupload=derive_device=cuda', 'overlay_cuda=eof_action=pass:repeatlast=0'],
]);

test('leaves the filters to the processor when a subtitle is burned into HDR', function (array $changes, array $streams, array $profile) {
    $command = new BuildFfmpegCommand(new CheckPlaybackCompatibility(new PickMainAudioTracks), new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle(
            mediaInfoWithStreams([compliantVideo(['codec_name' => 'vp9', ...$changes]), audioTrack('aac', 2, tags: ['language' => 'eng'], disposition: ['default' => 1]), ...$streams]),
            new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::universal()), ['burnForcedImageSubtitles' => true, ...$profile])),
            'in.mkv', 'out.mp4', hardware: HardwareEncoder::fromString('nvenc:0', decodes: true, filters: true),
        );

    expect($command->arguments->join(' '))->toContain('_nvenc', '-hwaccel cuda')->not->toContain('-hwaccel_output_format', '_cuda');
})->with([
    'subtitle burned into HDR' => [
        ['pix_fmt' => 'yuv420p10le', 'color_transfer' => 'smpte2084', 'color_primaries' => 'bt2020', 'color_space' => 'bt2020nc'],
        [['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'disposition' => ['forced' => 1], 'tags' => ['language' => 'eng']]],
        ['videoCodec' => VideoCodec::Hevc, 'hdrMode' => HdrMode::Keep],
    ],
]);

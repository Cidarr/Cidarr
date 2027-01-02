<?php

use App\Actions\CheckPlaybackCompatibility;
use App\Actions\ParseFfprobeOutput;
use App\Actions\PickMainAudioTracks;
use App\Data\CompatibilityReport;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use App\Enums\HdrMode;
use App\Enums\ProblemArea;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;

function checkUniversal(MediaInfo $info): CompatibilityReport
{
    return new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle($info, PlaybackProfile::universal());
}

test('passes files that already play everywhere', function (string $fixture) {
    $report = checkUniversal(mediaInfoFixture($fixture));

    expect($report->playsEverywhere())->toBeTrue()
        ->and($report->problems)->toBeEmpty();
})->with([
    'generated compliant clip' => ['generated/compliant'],
    'H.264 + AAC MP4 from a real library' => ['library/h264-aac-mp4'],
]);

test('explains what is wrong with the container', function (MediaInfo $info, array $reasons) {
    $report = checkUniversal($info);

    expect($report->reasonsFor(ProblemArea::Container)->all())->toBe($reasons);
})->with([
    'matroska' => [fn () => mediaInfoFixture('generated/untagged-colour'), ['The container is MKV; it needs to be MP4.']],
    'quicktime' => [fn () => mediaInfoFixture('synthetic/phone-portrait'), ['The container is QuickTime MOV; it needs to be MP4.']],
    'index at the end' => [fn () => mediaInfoFixture('generated/compliant')->withFaststart(false), ["The MP4's index sits at the end of the file, so players have to fetch the end before they can start."]],
]);

test('explains what is wrong with the video', function (MediaInfo $info, array $reasons) {
    $report = checkUniversal($info);

    expect($report->reasonsFor(ProblemArea::Video)->all())->toBe($reasons);
})->with([
    '4K HDR10 HEVC' => [fn () => mediaInfoFixture('generated/hdr10'), [
        'The video is H.265 (HEVC); it needs to be H.264.',
        'The resolution 3840×2160 is above 1920×1080.',
        'The video is 10-bit; it needs to be 8-bit.',
        'The video is HDR10; it needs to be tonemapped to SDR.',
    ]],
    '1080p60 at level 4.2' => [fn () => mediaInfoFixture('generated/60fps'), [
        'H.264 level 4.2 is above 4.1.',
        'The frame rate 60 fps is above 30 fps.',
    ]],
    'interlaced' => [fn () => mediaInfoFixture('generated/interlaced'), ['The video is interlaced; it needs to be deinterlaced.']],
    'anamorphic' => [fn () => mediaInfoFixture('generated/anamorphic'), ["The pixels aren't square (aspect ratio 16:11); the picture needs to be rescaled."]],
    'H.264 High 10' => [fn () => mediaInfoWithStreams([compliantVideo(['profile' => 'High 10', 'pix_fmt' => 'yuv420p10le'])]), [
        "H.264 profile High 10 isn't supported everywhere; it needs to be High, Main or Baseline.",
        'The video is 10-bit; it needs to be 8-bit.',
    ]],
    'missing H.264 profile' => [fn () => mediaInfoWithStreams([compliantVideo(['profile' => null])]), [
        'Unknown H.264 profile; it needs to be High, Main or Baseline.',
    ]],
    '4:2:2 chroma' => [fn () => mediaInfoWithStreams([compliantVideo(['pix_fmt' => 'yuv422p'])]), ['The chroma subsampling is 4:2:2; it needs to be 4:2:0.']],
    'wide colour gamut' => [fn () => mediaInfoWithStreams([compliantVideo(['color_primaries' => 'bt2020'])]), ['The colours are BT.2020 (wide colour gamut); they need to be BT.709.']],
    'embedded closed captions' => [fn () => mediaInfoWithStreams([compliantVideo(['closed_captions' => 1])]), ['The video has embedded closed captions; they need to be stripped.']],
    'a missing field order counts as progressive' => [fn () => mediaInfoWithStreams([compliantVideo(['field_order' => null])]), []],
    'portrait 1080×1920' => [fn () => mediaInfoWithStreams([compliantVideo(['width' => 1080, 'height' => 1920])]), []],
    'no video' => [fn () => mediaInfoWithStreams([audioTrack('aac', 2)]), ['There is no video track.']],
]);

test('treats a decoded interlaced first frame as interlaced even without a field order', function () {
    $info = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mp4', 'format_name' => 'mov,mp4,m4a,3gp,3g2,mj2'],
        'streams' => [['index' => 0, ...compliantVideo(['field_order' => null])]],
        'frames' => [['stream_index' => 0, 'interlaced_frame' => 1]],
    ]);

    $report = checkUniversal($info);

    expect($report->reasonsFor(ProblemArea::Video)->all())->toBe(['The video is interlaced; it needs to be deinterlaced.']);
});

test('explains what is wrong with the audio', function (MediaInfo $info, array $reasons) {
    $report = checkUniversal($info);

    expect($report->reasonsFor(ProblemArea::Audio)->all())->toBe($reasons);
})->with([
    'only surround' => [fn () => mediaInfoFixture('library/hevc-10bit-eac3-and-ac3-stereo'), [
        'There is no AAC stereo track in English; one will be made from #1 (E-AC-3 5.1).',
    ]],
    'DTS surround' => [fn () => mediaInfoFixture('library/h264-dts'), [
        'There is no AAC stereo track in English; one will be made from #1 (DTS 5.1).',
        "Audio #1 (DTS 5.1) isn't supported everywhere; it will be converted.",
    ]],
    'PCM surround' => [fn () => mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('pcm_s24le', 6, disposition: ['default' => 1]),
    ]), [
        'There is no AAC stereo track in English; one will be made from #1 (PCM 5.1).',
        "Audio #1 (PCM 5.1) isn't supported everywhere; it will be converted.",
    ]],
    'AAC stereo commentary does not count' => [fn () => mediaInfoFixture('generated/commentary'), [
        'There is no AAC stereo track in English; one will be made from #1 (AC-3 5.1).',
    ]],
    'one track missing per language' => [fn () => mediaInfoFixture('library/h264-near-square-sar-ac3-stereo'), [
        'There is no AAC stereo track in French; audio #1 (AC-3 Stereo) will be converted to AAC.',
        'There is no AAC stereo track in English; audio #2 (AC-3 Stereo) will be converted to AAC.',
    ]],
    'AAC stereo present but not the default' => [fn () => mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('eac3', 6, disposition: ['default' => 1]),
        audioTrack('aac', 2),
    ]), [
        "The default audio track #1 (E-AC-3 5.1) isn't AAC stereo; the AAC stereo track needs to be the default, because players start with it.",
    ]],
    'AAC stereo default with an EAC3 surround track kept' => [fn () => mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('aac', 2, disposition: ['default' => 1]),
        audioTrack('eac3', 6),
    ]), []],
    'HE-AAC is not AAC stereo' => [fn () => mediaInfoWithStreams([
        compliantVideo(),
        [...audioTrack('aac', 2), 'profile' => 'HE-AAC'],
    ]), [
        'There is no AAC stereo track in English; audio #1 (HE-AAC Stereo) will be converted to AAC.',
    ]],
    'prefers the track with the most channels when none is the default' => [fn () => mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('ac3', 2),
        audioTrack('eac3', 6),
    ]), [
        'There is no AAC stereo track in English; one will be made from #2 (E-AC-3 5.1).',
    ]],
    'groups tracks without a language together' => [fn () => mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('ac3', 2, ['language' => 'und']),
    ]), [
        'There is no AAC stereo track for untagged audio; audio #1 (AC-3 Stereo) will be converted to AAC.',
    ]],
    'falls back to the best track when every track looks like commentary' => [fn () => mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('ac3', 2, ['title' => 'Commentary'], ['comment' => 1]),
        audioTrack('ac3', 6, ['title' => 'Director commentary']),
    ]), [
        'There is no AAC stereo track in English; one will be made from #2 (AC-3 5.1).',
    ]],
    'names bibliographic ISO 639-2 language codes in English' => [fn () => mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('ac3', 2, ['language' => 'dut']),
    ]), [
        'There is no AAC stereo track in Dutch; audio #1 (AC-3 Stereo) will be converted to AAC.',
    ]],
    'no audio at all' => [fn () => mediaInfoWithStreams([compliantVideo()]), []],
]);

test('drops image subtitles and keeps text subtitles', function (MediaInfo $info, array $reasons) {
    $report = checkUniversal($info);

    expect($report->reasonsFor(ProblemArea::Subtitles)->all())->toBe($reasons);
})->with([
    'two PGS tracks' => [fn () => mediaInfoFixture('synthetic/dolby-vision-8'), [
        "Subtitles #3 and #4 are PGS image subtitles; MP4 can't hold them, so they will be dropped.",
    ]],
    'one VobSub track' => [fn () => mediaInfoFixture('synthetic/dvd'), [
        "Subtitle #2 is a VobSub image subtitle; MP4 can't hold it, so it will be dropped.",
    ]],
    'text subtitles only' => [fn () => mediaInfoFixture('generated/subtitles'), []],
]);

test('notes that ASS subtitles lose their styling when keeping ASS as plain MP4 text', function () {
    $universal = PlaybackProfile::universal();
    $keepAssAsText = new PlaybackProfile(
        name: 'Keep ASS as text',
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
        dropAssSubtitles: false,
    );

    $report = new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, disposition: ['default' => 1]),
            ['codec_type' => 'subtitle', 'codec_name' => 'ass', 'tags' => ['language' => 'eng']],
            ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'eng']],
        ]),
        $keepAssAsText,
    );

    expect($report->notes->all())->toBe(['Subtitle #2 is ASS; it will become plain text and lose its styling.'])
        ->and($report->playsEverywhere())->toBeTrue();
});

test('records both passed and failed checks for the UI', function () {
    $report = checkUniversal(mediaInfoFixture('generated/hdr10'));

    $failedLabels = $report->checks->reject->passed->pluck('label')->values()->all();
    $passedLabels = $report->checks->filter->passed->pluck('label')->values()->all();

    expect($failedLabels)->toContain('Video codec', 'Resolution', 'Bit depth', 'Dynamic range')
        ->and($passedLabels)->toContain('Frame rate', 'Chroma', 'Scan type', 'Pixel aspect');
});

test('accepts 4K and 60 fps video when the profile allows them', function () {
    $profile = new PlaybackProfile(
        name: '4K 60',
        maxLongSide: 3840,
        maxShortSide: 2160,
        maxFrameRate: 60.0,
        maxLevel: 52,
        videoProfiles: ['High', 'Main', 'Baseline', 'Constrained Baseline'],
        keptAudioCodecs: ['aac', 'ac3', 'eac3'],
        videoPreset: 'medium',
        videoCrf: 22,
        bitrateLadder: PlaybackProfile::universal()->bitrateLadder,
        stereoBitrate: 160,
        surroundBitrate: 640,
    );

    $report = new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(
        mediaInfoWithStreams([
            compliantVideo(['width' => 3840, 'height' => 2160, 'level' => 52, 'avg_frame_rate' => '60/1', 'r_frame_rate' => '60/1']),
            audioTrack('aac', 2, disposition: ['default' => 1]),
        ]),
        $profile,
    );

    expect($report->playsEverywhere())->toBeTrue()
        ->and($report->reasonsFor(ProblemArea::Video)->all())->toBe([]);
});

test('skips resolution and frame rate limits when the profile leaves them unlimited', function () {
    $profile = new PlaybackProfile(
        name: 'Unlimited',
        maxLongSide: null,
        maxShortSide: null,
        maxFrameRate: null,
        maxLevel: 52,
        videoProfiles: ['High', 'Main', 'Baseline', 'Constrained Baseline'],
        keptAudioCodecs: ['aac', 'ac3', 'eac3'],
        videoPreset: 'medium',
        videoCrf: 22,
        bitrateLadder: PlaybackProfile::universal()->bitrateLadder,
        stereoBitrate: 160,
        surroundBitrate: 640,
    );

    $report = new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(
        mediaInfoWithStreams([
            compliantVideo(['width' => 4096, 'height' => 2160, 'level' => 52, 'avg_frame_rate' => '120/1', 'r_frame_rate' => '120/1']),
            audioTrack('aac', 2, disposition: ['default' => 1]),
        ]),
        $profile,
    );

    expect($report->playsEverywhere())->toBeTrue()
        ->and($report->reasonsFor(ProblemArea::Video)->all())->toBe([]);
});

test('accepts MKV with PGS subtitles and TrueHD audio when container is MKV and audio mode is copy', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'MKV Passthrough',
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

    $report = new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('truehd', 8, disposition: ['default' => 1]),
            ['codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'tags' => ['language' => 'eng']],
            ['codec_type' => 'subtitle', 'codec_name' => 'ass', 'tags' => ['language' => 'eng']],
        ], format: 'matroska,webm'),
        $profile,
    );

    expect($report->playsEverywhere())->toBeTrue()
        ->and($report->problems)->toBeEmpty()
        ->and($report->notes)->toBeEmpty();
});

test('in MP4 copy mode flags only audio codecs that MP4 cannot hold', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'MP4 Copy',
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
        container: ContainerFormat::Mp4,
        audioMode: AudioMode::Copy,
    );

    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $eac3Only = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('eac3', 6, disposition: ['default' => 1]),
        ]),
        $profile,
    );

    $withTruehd = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('truehd', 8, disposition: ['default' => 1]),
        ]),
        $profile,
    );

    expect($eac3Only->playsEverywhere())->toBeTrue()
        ->and($withTruehd->playsEverywhere())->toBeFalse()
        ->and($withTruehd->reasonsFor(ProblemArea::Audio)->all())->toBe([
            "Audio #1 (TrueHD 7.1) can't be stored in MP4; it will be converted.",
        ]);
});

test('flags commentary, accessibility, surround, and filtered language tracks according to profile rules', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'Clean Stereo',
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
        dropAccessibility: false,
        audioLanguageMode: AudioLanguageMode::Keep,
        audioLanguages: ['eng', 'nld'],
    );

    $report = new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
            audioTrack('eac3', 6, ['language' => 'dut']),
            audioTrack('aac', 2, ['language' => 'eng', 'title' => 'Director Commentary'], ['comment' => 1]),
            audioTrack('aac', 2, ['language' => 'eng', 'title' => 'Audio Description'], ['visual_impaired' => 1]),
            audioTrack('aac', 2, ['language' => 'fre']),
        ]),
        $profile,
    );

    $audioReasons = $report->reasonsFor(ProblemArea::Audio)->all();

    expect($audioReasons)->toContain(
        'Audio #3 (AAC Stereo) is a commentary track; it will be dropped.',
        'Audio #5 (AAC Stereo) is in French; it will be dropped.',
        'There is no AAC stereo track in Dutch; one will be made from #2 (E-AC-3 5.1).',
        'Audio #2 (E-AC-3 5.1) is surround; it will be dropped.',
    )->and(collect($audioReasons)->contains(fn (string $reason): bool => str_contains($reason, '#4')))->toBeFalse();
});

test('never drops all audio when no track matches the language filter', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'English Only',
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
        audioLanguageMode: AudioLanguageMode::Keep,
        audioLanguages: ['eng'],
    );

    $report = new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'kor'], ['default' => 1]),
        ]),
        $profile,
    );

    expect($report->playsEverywhere())->toBeTrue()
        ->and($report->notes->all())->toContain('No audio tracks matched the kept languages, so the original audio (Korean) will be kept.');
});

test('falls back to only the primary language when a multi-dub file has no matching kept language', function () {
    $universal = PlaybackProfile::universal();
    $profile = new PlaybackProfile(
        name: 'English Only',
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
        audioLanguageMode: AudioLanguageMode::Keep,
        audioLanguages: ['eng'],
    );

    $report = new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'jpn'], ['default' => 1]),
            audioTrack('aac', 2, ['language' => 'fre']),
            audioTrack('aac', 2, ['language' => 'ger']),
        ]),
        $profile,
    );

    $audioReasons = $report->reasonsFor(ProblemArea::Audio)->all();

    expect($audioReasons)->toContain(
        'Audio #2 (AAC Stereo) is in French; it will be dropped.',
        'Audio #3 (AAC Stereo) is in German; it will be dropped.',
    )->and(collect($audioReasons)->contains(fn (string $reason): bool => str_contains($reason, '#1')))->toBeFalse()
        ->and($report->notes->all())->toContain('No audio tracks matched the kept languages, so the original audio (Japanese) will be kept.');
});

test('keepMainAudioOnly drops duplicate tracks and stays compliant after conversion in universal and stereo-only modes', function () {
    $universal = PlaybackProfile::universal();
    $universalMainOnly = new PlaybackProfile(
        name: 'Universal Main Only',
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
        audioMode: AudioMode::Universal,
        keepMainAudioOnly: true,
    );

    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $alreadyConverted = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
            audioTrack('ac3', 6, ['language' => 'eng']),
        ]),
        $universalMainOnly,
    );

    $withDuplicateSurround = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('eac3', 6, ['language' => 'eng'], ['default' => 1]),
            audioTrack('ac3', 6, ['language' => 'eng']),
            audioTrack('ac3', 2, ['language' => 'eng']),
        ]),
        $universalMainOnly,
    );

    expect($alreadyConverted->playsEverywhere())->toBeTrue()
        ->and($withDuplicateSurround->reasonsFor(ProblemArea::Audio)->all())->toContain(
            'Audio #2 (AC-3 5.1) is an extra audio track; it will be dropped.',
            'Audio #3 (AC-3 Stereo) is an extra audio track; it will be dropped.',
        );
});

test('filters subtitles by language and remove mode without a fallback', function () {
    $universal = PlaybackProfile::universal();
    $keepEnglish = new PlaybackProfile(
        name: 'Keep English Subs',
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
        subtitleLanguageMode: SubtitleLanguageMode::Keep,
        subtitleLanguages: ['eng'],
    );
    $removeAll = new PlaybackProfile(
        name: 'No Subs',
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
        subtitleMode: SubtitleMode::Remove,
    );

    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $noMatching = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
            ['codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'fre']],
        ]),
        $keepEnglish,
    );

    $removed = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
            ['codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'eng']],
        ]),
        $removeAll,
    );

    expect($noMatching->reasonsFor(ProblemArea::Subtitles)->all())->toBe(['Subtitle #2 is in French; it will be dropped.'])
        ->and($removed->reasonsFor(ProblemArea::Subtitles)->all())->toBe(['Subtitle #2 will be removed by this profile.']);
});

test('flags embedded text subtitles for extraction in external subtitle mode', function () {
    $universal = PlaybackProfile::universal();
    $externalProfile = new PlaybackProfile(
        name: 'External Subs',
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

    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $withEmbedded = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
            ['codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'eng']],
        ]),
        $externalProfile,
    );

    $afterExtraction = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
        ]),
        $externalProfile,
    );

    expect($withEmbedded->reasonsFor(ProblemArea::Subtitles)->all())->toBe(['Subtitle #2 will be saved as a separate file.'])
        ->and($afterExtraction->playsEverywhere())->toBeTrue();
});

test('flags non-standard language tags only when fixLanguageTags is enabled', function () {
    $universal = PlaybackProfile::universal();
    $strictTags = new PlaybackProfile(
        name: 'Clean Tags',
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
        fixLanguageTags: true,
    );

    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $messy = mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('aac', 2, ['language' => 'dut'], ['default' => 1]),
        ['codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'en']],
    ]);

    $clean = mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('aac', 2, ['language' => 'nld'], ['default' => 1]),
        ['codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'eng']],
        ['codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'und']],
    ]);

    expect($compat->handle($messy, $universal)->playsEverywhere())->toBeTrue()
        ->and($compat->handle($messy, $strictTags)->reasonsFor(ProblemArea::Audio)->all())->toContain("Audio #1 (AAC Stereo) uses language tag 'dut'; it will be normalized to 'nld'.")
        ->and($compat->handle($messy, $strictTags)->reasonsFor(ProblemArea::Subtitles)->all())->toContain("Subtitle #2 uses language tag 'en'; it will be normalized to 'eng'.")
        ->and($compat->handle($clean, $strictTags)->playsEverywhere())->toBeTrue();
});

test('drops ASS and SSA subtitles by default in MP4 embedded mode but keeps them in MKV', function () {
    $universal = PlaybackProfile::universal();
    $mkvProfile = new PlaybackProfile(
        name: 'MKV',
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
        dropAssSubtitles: true,
    );

    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $mp4Report = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
            ['codec_type' => 'subtitle', 'codec_name' => 'ass', 'tags' => ['language' => 'eng']],
            ['codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'eng']],
        ]),
        $universal,
    );

    $mkvReport = $compat->handle(
        mediaInfoWithStreams([
            compliantVideo(),
            audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
            ['codec_type' => 'subtitle', 'codec_name' => 'ass', 'tags' => ['language' => 'eng']],
        ], 'matroska,webm'),
        $mkvProfile,
    );

    expect($mp4Report->reasonsFor(ProblemArea::Subtitles)->all())->toBe(['Subtitle #2 is ASS; MP4 strips its styling, so it will be dropped.'])
        ->and($mp4Report->notes->all())->toBe([])
        ->and($mkvReport->playsEverywhere())->toBeTrue();
});

test('HEVC profile accepts H.264 8-bit and HEVC 10-bit HDR/Dolby Vision, while HevcOnly flags H.264', function () {
    $universal = PlaybackProfile::universal();
    $hevcKeepHdr = new PlaybackProfile(
        name: '4K HDR',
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
    $hevcOnly = new PlaybackProfile(
        name: 'HEVC Only',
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
        videoCodec: VideoCodec::Hevc,
        hdrMode: HdrMode::Keep,
    );

    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $h264Mkv = mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ], 'matroska,webm');

    $hevc10HdrMkv = mediaInfoWithStreams([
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

    expect($compat->handle($h264Mkv, $hevcKeepHdr)->playsEverywhere())->toBeTrue()
        ->and($compat->handle($hevc10HdrMkv, $hevcKeepHdr)->playsEverywhere())->toBeTrue()
        ->and($compat->handle($h264Mkv, $hevcOnly)->reasonsFor(ProblemArea::Video)->all())
        ->toBe(['The video is H.264; it needs to be H.265 (HEVC).']);
});

test('keeps the codecs an AV1 profile allows and flags the others', function (VideoCodec $codec, array $video, array $problems) {
    $profile = new PlaybackProfile(...array_replace(get_object_vars(PlaybackProfile::universal()), ['videoCodec' => $codec]));

    expect(new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(mediaInfoWithStreams([compliantVideo($video), audioTrack('aac', 2)]), $profile)->reasonsFor(ProblemArea::Video)->all())->toBe($problems);
})->with(function (): array {
    $hevc = ['codec_name' => 'hevc', 'codec_tag_string' => 'hvc1', 'profile' => 'Main 10', 'level' => 120, 'pix_fmt' => 'yuv420p10le'];
    $av1 = ['codec_name' => 'av1', 'codec_tag_string' => 'av01', 'profile' => 'Main', 'level' => 13, 'pix_fmt' => 'yuv420p10le'];

    return [
        'AV1 stays' => [VideoCodec::H264OrHevcOrAv1, $av1, []],
        'H.264 stays' => [VideoCodec::H264OrHevcOrAv1, [], []],
        'H.265 stays' => [VideoCodec::H264OrHevcOrAv1, $hevc, []],
        'VP9 is converted' => [VideoCodec::H264OrHevcOrAv1, ['codec_name' => 'vp9'], ['The video is VP9; it needs to be H.264, H.265 or AV1.']],
        'AV1 stays with AV1 only' => [VideoCodec::Av1, $av1, []],
        'H.264 is converted with AV1 only' => [VideoCodec::Av1, [], ['The video is H.264; it needs to be AV1.']],
        'H.265 is converted with AV1 only' => [VideoCodec::Av1, $hevc, ['The video is H.265 (HEVC); it needs to be AV1.']],
    ];
});

test('flags non-Apple MP4 HEVC tags and optionally flags Dolby Vision Profile 5 only', function () {
    $universal = PlaybackProfile::universal();
    $mp4DvProfile = new PlaybackProfile(
        name: 'MP4 DV',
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
        container: ContainerFormat::Mp4,
        videoCodec: VideoCodec::H264OrHevc,
        hdrMode: HdrMode::Keep,
        convertDvProfile5: true,
    );

    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $hev1Mp4 = mediaInfoWithStreams([
        compliantVideo(['codec_name' => 'hevc', 'codec_tag_string' => 'hev1', 'profile' => 'Main 10', 'level' => 150, 'pix_fmt' => 'yuv420p10le']),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ]);

    $hvc1Mp4 = mediaInfoWithStreams([
        compliantVideo(['codec_name' => 'hevc', 'codec_tag_string' => 'hvc1', 'profile' => 'Main 10', 'level' => 150, 'pix_fmt' => 'yuv420p10le']),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ]);

    $dv5 = mediaInfoWithStreams([
        compliantVideo([
            'codec_name' => 'hevc',
            'codec_tag_string' => 'dvh1',
            'profile' => 'Main 10',
            'level' => 150,
            'pix_fmt' => 'yuv420p10le',
            'side_data_list' => [['side_data_type' => 'DOVI configuration record', 'dv_profile' => 5]],
        ]),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ]);

    $dv8 = mediaInfoWithStreams([
        compliantVideo([
            'codec_name' => 'hevc',
            'codec_tag_string' => 'dvh1',
            'profile' => 'Main 10',
            'level' => 150,
            'pix_fmt' => 'yuv420p10le',
            'color_transfer' => 'smpte2084',
            'color_primaries' => 'bt2020',
            'side_data_list' => [['side_data_type' => 'DOVI configuration record', 'dv_profile' => 8]],
        ]),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ]);

    expect($compat->handle($hev1Mp4, $mp4DvProfile)->reasonsFor(ProblemArea::Video)->all())
        ->toBe(["The MP4 HEVC track uses tag 'hev1'; it needs to be 'hvc1' for Apple and TV players."])
        ->and($compat->handle($hvc1Mp4, $mp4DvProfile)->playsEverywhere())->toBeTrue()
        ->and($compat->handle($dv5, $mp4DvProfile)->reasonsFor(ProblemArea::Video)->all())
        ->toBe(['The video is Dolby Vision Profile 5 (no HDR10 fallback); it will be tonemapped to SDR.'])
        ->and($compat->handle($dv8, $mp4DvProfile)->playsEverywhere())->toBeTrue();
});

test('enforces max bitrate on bloated H.264 files (including MKV format bitrate) when enforceMaxBitrate is enabled', function () {
    $yify = PlaybackProfile::yify();
    $compat = new CheckPlaybackCompatibility(new PickMainAudioTracks);

    $bloatedMp4 = mediaInfoWithStreams([
        compliantVideo(['bit_rate' => '15000000']),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ]);

    $compactMp4 = mediaInfoWithStreams([
        compliantVideo(['bit_rate' => '2300000']),
        audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]),
    ]);

    $bloatedMkv = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'remux.mkv', 'format_name' => 'matroska,webm', 'bit_rate' => '12000000'],
        'streams' => [
            ['index' => 0, ...compliantVideo()],
            ['index' => 1, ...audioTrack('aac', 2, ['language' => 'eng'], ['default' => 1]), 'bit_rate' => '128000'],
        ],
    ]);

    expect($compat->handle($bloatedMp4, $yify)->reasonsFor(ProblemArea::Video)->all())
        ->toBe(['The average video bitrate (15,000 kb/s) is above the 2,250 kb/s target for 1080p.'])
        ->and($compat->handle($compactMp4, $yify)->playsEverywhere())->toBeTrue()
        ->and($compat->handle($bloatedMkv, $yify)->reasonsFor(ProblemArea::Video)->all())
        ->toBe(['The average video bitrate (11,872 kb/s) is above the 2,250 kb/s target for 1080p.']);
});

test('reports the bitrate limit of the output resolution when the profile scales the video down', function () {
    $yify = PlaybackProfile::yify();
    $yify720p = new PlaybackProfile(
        name: 'YIFY 720p',
        maxLongSide: 1280,
        maxShortSide: 720,
        maxFrameRate: $yify->maxFrameRate,
        maxLevel: $yify->maxLevel,
        videoProfiles: $yify->videoProfiles,
        keptAudioCodecs: $yify->keptAudioCodecs,
        videoPreset: $yify->videoPreset,
        videoCrf: $yify->videoCrf,
        bitrateLadder: $yify->bitrateLadder,
        stereoBitrate: $yify->stereoBitrate,
        surroundBitrate: $yify->surroundBitrate,
        limitMaxBitrate: true,
        enforceMaxBitrate: true,
    );

    $report = new CheckPlaybackCompatibility(new PickMainAudioTracks)->handle(
        mediaInfoWithStreams([
            compliantVideo(['bit_rate' => '5979000']),
            audioTrack('aac', 2, disposition: ['default' => 1]),
        ]),
        $yify720p,
    );

    expect($report->reasonsFor(ProblemArea::Video)->all())->toBe([
        'The resolution 1920×1080 is above 1280×720.',
        'The average video bitrate (5,979 kb/s) is above the 1,150 kb/s peak limit for 720p.',
    ]);
});

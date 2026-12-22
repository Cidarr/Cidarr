<?php

use App\Actions\CheckPlaybackCompatibility;
use App\Actions\ParseFfprobeOutput;
use App\Actions\PickMainAudioTracks;
use App\Data\CompatibilityReport;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Enums\ProblemArea;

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

test('notes that ASS subtitles lose their styling without counting it as a problem', function () {
    $report = checkUniversal(mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('aac', 2, disposition: ['default' => 1]),
        ['codec_type' => 'subtitle', 'codec_name' => 'ass', 'tags' => ['language' => 'eng']],
        ['codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'eng']],
    ]));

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

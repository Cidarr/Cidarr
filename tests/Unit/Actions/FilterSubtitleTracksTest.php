<?php

use App\Actions\FilterSubtitleTracks;
use App\Data\PlaybackProfile;
use App\Enums\ContainerFormat;
use App\Enums\SubtitleMode;

/**
 * @param  array<string, int>  $disposition
 * @return array<string, mixed>
 */
function subtitleTrack(string $codec, ?string $language = 'eng', ?string $title = null, array $disposition = []): array
{
    return [
        'codec_type' => 'subtitle',
        'codec_name' => $codec,
        'tags' => collect(['language' => $language, 'title' => $title])->filter()->all(),
        'disposition' => $disposition,
    ];
}

function mainSubtitleOnlyProfile(ContainerFormat $container = ContainerFormat::Mp4, SubtitleMode $subtitleMode = SubtitleMode::Embedded): PlaybackProfile
{
    $universal = PlaybackProfile::universal();

    return new PlaybackProfile(
        name: 'Main subtitle only',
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
        container: $container,
        subtitleMode: $subtitleMode,
        keepMainSubtitleOnly: true,
    );
}

test('keeps one main subtitle per language and explains why the others are dropped', function () {
    $streams = mediaInfoWithStreams([
        subtitleTrack('subrip', title: 'English (SDH)'),
        subtitleTrack('subrip'),
        subtitleTrack('subrip', disposition: ['hearing_impaired' => 1]),
        subtitleTrack('subrip', title: 'Director Commentary'),
        subtitleTrack('subrip'),
        subtitleTrack('subrip', 'dut'),
    ])->subtitleStreams;

    $filtered = new FilterSubtitleTracks()->handle($streams, mainSubtitleOnlyProfile());

    expect($filtered['kept']->pluck('index')->all())->toBe([1, 5])
        ->and($filtered['dropped']->pluck('reason')->all())->toBe([
            'Subtitle #0 is an SDH track; it will be dropped.',
            'Subtitle #2 is an SDH track; it will be dropped.',
            'Subtitle #3 is a commentary track; it will be dropped.',
            'Subtitle #4 is an extra subtitle track; it will be dropped.',
        ]);
});

test('chooses which subtitles to keep when only the main one is wanted', function (array $tracks, PlaybackProfile $profile, array $kept) {
    $streams = mediaInfoWithStreams($tracks)->subtitleStreams;

    $filtered = new FilterSubtitleTracks()->handle($streams, $profile);

    expect($filtered['kept']->pluck('index')->all())->toBe($kept);
})->with([
    'SDH stays when it is the only one in its language' => [
        fn () => [subtitleTrack('subrip', title: 'SDH'), subtitleTrack('subrip', 'dut')],
        fn () => mainSubtitleOnlyProfile(),
        [0, 1],
    ],
    'a regular track wins from a default SDH track' => [
        fn () => [subtitleTrack('subrip', title: 'SDH', disposition: ['default' => 1, 'hearing_impaired' => 1]), subtitleTrack('subrip')],
        fn () => mainSubtitleOnlyProfile(),
        [1],
    ],
    'forced tracks stay next to the main track' => [
        fn () => [subtitleTrack('subrip', disposition: ['default' => 1, 'forced' => 1]), subtitleTrack('subrip', title: 'English [Forced]'), subtitleTrack('subrip'), subtitleTrack('subrip', title: 'SDH')],
        fn () => mainSubtitleOnlyProfile(),
        [0, 1, 2],
    ],
    'text SDH stays in MP4 when the regular track is an image' => [
        fn () => [subtitleTrack('hdmv_pgs_subtitle'), subtitleTrack('subrip', title: 'English (SDH)')],
        fn () => mainSubtitleOnlyProfile(),
        [0, 1],
    ],
    'text SDH stays as a separate file when the regular track is an image' => [
        fn () => [subtitleTrack('hdmv_pgs_subtitle'), subtitleTrack('subrip', title: 'English (SDH)')],
        fn () => mainSubtitleOnlyProfile(ContainerFormat::Mkv, SubtitleMode::External),
        [0, 1],
    ],
    'a regular image track wins from text SDH in MKV' => [
        fn () => [subtitleTrack('subrip', title: 'English (SDH)'), subtitleTrack('hdmv_pgs_subtitle')],
        fn () => mainSubtitleOnlyProfile(ContainerFormat::Mkv),
        [1],
    ],
    'text wins from an image track in MKV' => [
        fn () => [subtitleTrack('hdmv_pgs_subtitle', disposition: ['default' => 1]), subtitleTrack('subrip')],
        fn () => mainSubtitleOnlyProfile(ContainerFormat::Mkv),
        [1],
    ],
    'tracks without a language tag stay because they can be different languages' => [
        fn () => [subtitleTrack('subrip', null), subtitleTrack('subrip', null)],
        fn () => mainSubtitleOnlyProfile(),
        [0, 1],
    ],
]);

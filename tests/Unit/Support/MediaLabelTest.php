<?php

use App\Support\MediaLabel;

test('formats video, audio and subtitle codecs in plain language', function (?string $codec, string $expected) {
    expect(MediaLabel::codec($codec))->toBe($expected);
})->with([
    'H.264' => ['h264', 'H.264'],
    'HEVC' => ['hevc', 'H.265 (HEVC)'],
    'MPEG-2' => ['mpeg2video', 'MPEG-2'],
    'MPEG-4' => ['mpeg4', 'MPEG-4'],
    'VC-1' => ['vc1', 'VC-1'],
    'VP9' => ['vp9', 'VP9'],
    'AV1' => ['av1', 'AV1'],
    'AAC' => ['aac', 'AAC'],
    'AC-3' => ['ac3', 'AC-3'],
    'E-AC-3' => ['eac3', 'E-AC-3'],
    'DTS' => ['dts', 'DTS'],
    'TrueHD' => ['truehd', 'TrueHD'],
    'FLAC' => ['flac', 'FLAC'],
    'Opus' => ['opus', 'Opus'],
    'MP3' => ['mp3', 'MP3'],
    'Vorbis' => ['vorbis', 'Vorbis'],
    'PCM 24-bit' => ['pcm_s24le', 'PCM'],
    'PCM 16-bit' => ['pcm_s16le', 'PCM'],
    'SRT' => ['subrip', 'SRT'],
    'ASS' => ['ass', 'ASS'],
    'PGS' => ['hdmv_pgs_subtitle', 'PGS'],
    'VobSub' => ['dvd_subtitle', 'VobSub'],
    'MP4 Text' => ['mov_text', 'MP4 Text'],
    'WebVTT' => ['webvtt', 'WebVTT'],
    'DVB' => ['dvb_subtitle', 'DVB'],
    'unknown fallback' => ['custom_codec', 'CUSTOM CODEC'],
    'null fallback' => [null, 'Unknown'],
]);

test('formats container names including ffprobe comma lists', function (?string $format, string $expected) {
    expect(MediaLabel::container($format))->toBe($expected);
})->with([
    'matroska,webm' => ['matroska,webm', 'MKV'],
    'matroska' => ['matroska', 'MKV'],
    'mp4 ffprobe list' => ['mov,mp4,m4a,3gp,3g2,mj2', 'MP4'],
    'avi' => ['avi', 'AVI'],
    'mpegts' => ['mpegts', 'MPEG-TS'],
    'webm' => ['webm', 'WebM'],
    'm4v' => ['m4v', 'M4V'],
    'null fallback' => [null, 'Unknown'],
]);

test('formats channel layouts and falls back to channel counts', function (int $channels, ?string $layout, string $expected) {
    expect(MediaLabel::channels($channels, $layout))->toBe($expected);
})->with([
    'mono count' => [1, null, 'Mono'],
    'stereo count' => [2, null, 'Stereo'],
    '5.1 count' => [6, null, '5.1'],
    '7.1 count' => [8, null, '7.1'],
    '5.1 side layout' => [6, '5.1(side)', '5.1'],
    '2.1 explicit layout' => [3, '2.1', '2.1'],
    'fallback count' => [4, null, '4 ch'],
]);

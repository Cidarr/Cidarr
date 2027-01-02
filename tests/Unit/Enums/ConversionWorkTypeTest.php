<?php

use App\Actions\CheckPlaybackCompatibility;
use App\Enums\ConversionWorkType;
use App\Enums\MediaFileStatus;

test('classifies caption-only and level-only MP4 fixes as metadata via check labels', function (array $failedLabels, string $container, ConversionWorkType $expected) {
    $checks = collect($failedLabels)
        ->map(fn (string $label): array => [
            'area' => 'video',
            'label' => $label,
            'passed' => false,
            'detail' => 'Needs fix',
        ])
        ->all();

    expect(ConversionWorkType::fromSteps(['Copy video #0 (H.264 1920×1080) as it is.'], $checks, $container))
        ->toBe($expected);
})->with([
    'embedded captions in MP4' => [[CheckPlaybackCompatibility::CLOSED_CAPTIONS_CHECK], 'mov,mp4,m4a,3gp,3g2,mj2', ConversionWorkType::Metadata],
    'H.264 level in MP4' => [[CheckPlaybackCompatibility::H264_LEVEL_CHECK], 'mp4', ConversionWorkType::Metadata],
    'faststart and captions in MP4' => [[CheckPlaybackCompatibility::FASTSTART_CHECK, CheckPlaybackCompatibility::CLOSED_CAPTIONS_CHECK], 'mp4', ConversionWorkType::Metadata],
    'embedded captions in MKV remux' => [[CheckPlaybackCompatibility::CLOSED_CAPTIONS_CHECK], 'matroska,webm', ConversionWorkType::Remux],
]);

test('classifies conversion steps across video, audio, metadata and remux work types', function (array $steps, ?string $container, ConversionWorkType $expected) {
    expect(ConversionWorkType::fromSteps($steps, [], $container))->toBe($expected);
})->with([
    'video re-encode' => [['Encode video #0 to H.264 1920×1080 (high quality, up to 6 Mb/s).'], 'matroska', ConversionWorkType::Video],
    'default AAC stereo track creation' => [
        ['Copy video #0 (H.264 1920×1080) as it is.', 'Make a default AAC stereo track in English from audio #1 (E-AC-3 5.1).'],
        'matroska',
        ConversionWorkType::Audio,
    ],
    'non-default AAC stereo track creation' => [
        ['Copy video #0 (H.264 1920×1080) as it is.', 'Make an AAC stereo track in French from audio #2 (E-AC-3 5.1).'],
        'matroska',
        ConversionWorkType::Audio,
    ],
    'audio conversion' => [
        ['Copy video #0 (H.264 1920×1080) as it is.', 'Convert audio #1 (DTS 5.1) to AC-3 5.1.'],
        'matroska',
        ConversionWorkType::Audio,
    ],
    'MP4 bitstream caption strip' => [
        ['Copy video #0 (H.264 1920×1080) and strip embedded closed captions.'],
        'mp4',
        ConversionWorkType::Metadata,
    ],
    'MKV copy remux' => [
        ['Copy video #0 (H.264 1920×1080) as it is.'],
        'matroska,webm',
        ConversionWorkType::Remux,
    ],
]);

test('uses Title Case labels for media file statuses', function (MediaFileStatus $status, string $expected) {
    expect($status->label())->toBe($expected);
})->with([
    'matches profile' => [MediaFileStatus::MatchesProfile, 'Matches Profile'],
    'needs work' => [MediaFileStatus::NeedsWork, 'Needs Work'],
    'pending' => [MediaFileStatus::Pending, 'Pending'],
    'missing' => [MediaFileStatus::Missing, 'Missing'],
    'error' => [MediaFileStatus::Error, 'Error'],
]);

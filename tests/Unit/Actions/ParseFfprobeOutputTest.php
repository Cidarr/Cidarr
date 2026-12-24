<?php

use App\Actions\ParseFfprobeOutput;
use App\Enums\ChromaSubsampling;
use App\Enums\DynamicRange;
use App\Enums\FieldOrder;
use App\Exceptions\InvalidFfprobeOutput;

test('picks the first stream that is not cover art as the primary video', function () {
    $info = new ParseFfprobeOutput()->handle(probeFixture('generated/cover-art'));

    expect($info->primaryVideo()?->index)->toBe(0)
        ->and($info->primaryVideo()?->codec)->toBe('h264')
        ->and($info->coverArt()->pluck('index')->all())->toBe([2]);
});

test('treats image codecs as cover art even without the cover art flag', function () {
    $info = new ParseFfprobeOutput()->handle(probeFixture('synthetic/frame-cropping'));

    expect($info->primaryVideo()?->index)->toBe(0)
        ->and($info->coverArt()->pluck('codec')->all())->toBe(['png']);
});

test('scales codec levels to standard decimal values', function (string $fixture, string $codec, ?string $profile, ?float $level) {
    $video = new ParseFfprobeOutput()->handle(probeFixture($fixture))->primaryVideo();

    expect($video?->codec)->toBe($codec)
        ->and($video?->profile)->toBe($profile)
        ->and($video?->levelNumber())->toBe($level);
})->with([
    'H.264 High 4.1' => ['generated/compliant', 'h264', 'High', 4.1],
    'HEVC Main 10 level 5' => ['generated/hdr10', 'hevc', 'Main 10', 5.0],
    'MPEG-4 Part 2' => ['generated/mpeg4', 'mpeg4', 'Simple Profile', null],
]);

test('derives bit depth and chroma subsampling from the pixel format', function (string $fixture, int $bitDepth, ChromaSubsampling $chroma) {
    $video = new ParseFfprobeOutput()->handle(probeFixture($fixture))->primaryVideo();

    expect($video?->bitDepth)->toBe($bitDepth)
        ->and($video?->chromaSubsampling)->toBe($chroma);
})->with([
    '8-bit' => ['generated/compliant', 8, ChromaSubsampling::Yuv420],
    '10-bit' => ['generated/hdr10', 10, ChromaSubsampling::Yuv420],
    '12-bit' => ['generated/hevc-12bit', 12, ChromaSubsampling::Yuv420],
]);

test('detects the dynamic range of the video', function (string $fixture, DynamicRange $range, ?int $dolbyVisionProfile) {
    $video = new ParseFfprobeOutput()->handle(probeFixture($fixture))->primaryVideo();

    expect($video?->dynamicRange)->toBe($range)
        ->and($video?->dolbyVisionProfile)->toBe($dolbyVisionProfile);
})->with([
    'SDR' => ['generated/compliant', DynamicRange::Sdr, null],
    'HDR10' => ['generated/hdr10', DynamicRange::Hdr10, null],
    'HLG' => ['generated/hlg', DynamicRange::Hlg, null],
    'Dolby Vision profile 5' => ['synthetic/dolby-vision-5', DynamicRange::DolbyVision, 5],
    'Dolby Vision profile 8' => ['synthetic/dolby-vision-8', DynamicRange::DolbyVision, 8],
    'HDR10+ from the first frame' => ['synthetic/hdr10-plus', DynamicRange::Hdr10Plus, null],
]);

test('maps field order values and interlaced status', function (string $fixture, FieldOrder $fieldOrder, bool $interlaced) {
    $video = new ParseFfprobeOutput()->handle(probeFixture($fixture))->primaryVideo();

    expect($video?->fieldOrder)->toBe($fieldOrder)
        ->and($video?->fieldOrder->isInterlaced())->toBe($interlaced);
})->with([
    'progressive' => ['generated/compliant', FieldOrder::Progressive, false],
    'interlaced, coded top first' => ['generated/interlaced', FieldOrder::TopCodedBottomFirst, true],
    'interlaced DVD' => ['synthetic/dvd', FieldOrder::TopFieldFirst, true],
    'not reported' => ['generated/mpeg4', FieldOrder::Unknown, false],
]);

test('evaluates sample aspect ratio tolerance and frame cropping', function (string $fixture, string $ratio, bool $anamorphic) {
    $video = new ParseFfprobeOutput()->handle(probeFixture($fixture))->primaryVideo();

    expect($video?->sampleAspectRatio?->toString())->toBe($ratio)
        ->and($video?->isAnamorphic())->toBe($anamorphic);
})->with([
    'square pixels' => ['generated/compliant', '1:1', false],
    'PAL anamorphic' => ['generated/anamorphic', '16:11', true],
    'DVD widescreen' => ['synthetic/dvd', '64:45', true],
    'within 1% of square' => ['library/h264-near-square-sar-ac3-stereo', '799:800', false],
    'cropped by frame cropping metadata' => ['synthetic/frame-cropping', '4:3', false],
]);

test('flags a frame rate that may vary when the average differs from the base rate', function (string $fixture, bool $variable) {
    $video = new ParseFfprobeOutput()->handle(probeFixture($fixture))->primaryVideo();

    expect($video?->mayHaveVariableFrameRate())->toBe($variable);
})->with([
    'constant 25 fps' => ['generated/compliant', false],
    'constant 23.976 fps' => ['synthetic/blu-ray-1080p', false],
    'phone averaging 29.95 of 30 fps' => ['synthetic/phone-portrait', true],
]);

test('reads mp4 track names while filtering generic handler names', function () {
    $info = new ParseFfprobeOutput()->handle(probeFixture('synthetic/phone-portrait'));

    expect($info->primaryVideo()?->title)->toBeNull()
        ->and($info->audioStreams[0]->title)->toBeNull()
        ->and($info->audioStreams[1]->title)->toBe('Director commentary')
        ->and($info->subtitleStreams[0]->title)->toBe('English subtitles');
});

test('treats an undetermined language as missing', function () {
    $video = new ParseFfprobeOutput()->handle(probeFixture('generated/compliant'))->primaryVideo();

    expect($video?->language)->toBeNull();
});

test('ignores the empty codec tag that matroska reports', function (string $fixture, ?string $codecTag) {
    $video = new ParseFfprobeOutput()->handle(probeFixture($fixture))->primaryVideo();

    expect($video?->codecTag)->toBe($codecTag);
})->with([
    'mp4' => ['generated/compliant', 'avc1'],
    'matroska' => ['generated/subtitles', null],
]);

test('reads chapter counts from ffprobe output', function () {
    $withoutChapters = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mp4', 'format_name' => 'mp4'],
        'streams' => [compliantVideo()],
    ]);

    $withChapters = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mp4', 'format_name' => 'mp4'],
        'streams' => [compliantVideo()],
        'chapters' => [
            ['id' => 0, 'start_time' => '0.000', 'end_time' => '60.000'],
            ['id' => 1, 'start_time' => '60.000', 'end_time' => '120.000'],
        ],
    ]);

    expect($withoutChapters->chapterCount)->toBe(0)
        ->and($withChapters->chapterCount)->toBe(2);
});

test('rejects output without a format or streams section', function () {
    new ParseFfprobeOutput()->handle(['streams' => []]);
})->throws(InvalidFfprobeOutput::class);

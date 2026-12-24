<?php

use App\Actions\ClearMp4SubtitleEnabledFlags;
use Illuminate\Support\Facades\Storage;

function mp4Box(string $type, string $payload = ''): string
{
    return pack('N', 8 + strlen($payload)).$type.$payload;
}

function mp4LargeBox(string $type, string $payload = ''): string
{
    return pack('N', 1).$type.pack('J', 16 + strlen($payload)).$payload;
}

function mp4Track(string $handler, int $flags = 0x000003): string
{
    $tkhdPayload = pack('C', 0).substr(pack('N', $flags), 1, 3).str_repeat("\x00", 80);
    $hdlrPayload = pack('N', 0).pack('N', 0).$handler.str_repeat("\x00", 12)."Handler\x00";

    return mp4Box('trak', mp4Box('tkhd', $tkhdPayload).mp4Box('mdia', mp4Box('hdlr', $hdlrPayload)));
}

/**
 * @return array<int, array{handler: string, flags: int}>
 */
function readMp4TrackFlags(string $bytes): array
{
    $parseBoxes = static function (string $buffer, int $start, int $end): array {
        $boxes = [];
        $offset = $start;

        while ($offset + 8 <= $end) {
            /** @var array{1: int} $rawSize */
            $rawSize = unpack('N', $buffer, $offset);
            $size = $rawSize[1];
            $type = substr($buffer, $offset + 4, 4);
            $headerSize = 8;

            if ($size === 1) {
                /** @var array{1: int} $largeSize */
                $largeSize = unpack('J', $buffer, $offset + 8);
                $size = $largeSize[1];
                $headerSize = 16;
            } elseif ($size === 0) {
                $size = $end - $offset;
            }

            if ($size < $headerSize) {
                break;
            }

            $boxes[] = [
                'type' => $type,
                'contentStart' => $offset + $headerSize,
                'end' => min($end, $offset + $size),
            ];
            $offset += $size;
        }

        return $boxes;
    };

    $tracks = [];

    foreach ($parseBoxes($bytes, 0, strlen($bytes)) as $topBox) {
        if ($topBox['type'] !== 'moov') {
            continue;
        }

        foreach ($parseBoxes($bytes, $topBox['contentStart'], $topBox['end']) as $child) {
            if ($child['type'] !== 'trak') {
                continue;
            }

            $flags = null;
            $handler = null;

            foreach ($parseBoxes($bytes, $child['contentStart'], $child['end']) as $trakBox) {
                if ($trakBox['type'] === 'tkhd') {
                    /** @var array{1: int} $unpacked */
                    $unpacked = unpack('N', "\x00".substr($bytes, $trakBox['contentStart'] + 1, 3));
                    $flags = $unpacked[1];
                }

                if ($trakBox['type'] === 'mdia') {
                    foreach ($parseBoxes($bytes, $trakBox['contentStart'], $trakBox['end']) as $mdiaBox) {
                        if ($mdiaBox['type'] === 'hdlr') {
                            $handler = substr($bytes, $mdiaBox['contentStart'] + 8, 4);
                        }
                    }
                }
            }

            if ($handler !== null && $flags !== null) {
                $tracks[] = ['handler' => $handler, 'flags' => $flags];
            }
        }
    }

    return $tracks;
}

test('clears the enabled bit on non-default subtitle tracks while leaving default, forced and non-subtitle tracks alone', function () {
    Storage::fake();

    $mp4 = mp4Box('ftyp', 'isom')
        .mp4Box('moov',
            mp4Track('vide', 0x000003)
            .mp4Track('soun', 0x000003)
            .mp4Track('sbtl', 0x000003)
            .mp4Track('sbtl', 0x000003)
            .mp4Track('sbtl', 0x000007)
            .mp4Track('text', 0x000003),
        )
        .mp4Box('mdat', 'media');

    Storage::put('movie.mp4', $mp4);

    app(ClearMp4SubtitleEnabledFlags::class)->handle(Storage::path('movie.mp4'), [false, true, false]);

    expect(readMp4TrackFlags(Storage::get('movie.mp4')))->toBe([
        ['handler' => 'vide', 'flags' => 0x000003],
        ['handler' => 'soun', 'flags' => 0x000003],
        ['handler' => 'sbtl', 'flags' => 0x000002],
        ['handler' => 'sbtl', 'flags' => 0x000003],
        ['handler' => 'sbtl', 'flags' => 0x000006],
        ['handler' => 'text', 'flags' => 0x000003],
    ]);
});

test('handles 64-bit boxes and moov placed after mdat', function () {
    Storage::fake();

    $mp4 = mp4Box('ftyp', 'isom')
        .mp4LargeBox('mdat', 'media')
        .mp4Box('moov', mp4Track('vide', 0x000003).mp4Track('sbtl', 0x000003));

    Storage::put('movie.mp4', $mp4);

    app(ClearMp4SubtitleEnabledFlags::class)->handle(Storage::path('movie.mp4'), [false]);

    expect(readMp4TrackFlags(Storage::get('movie.mp4')))->toBe([
        ['handler' => 'vide', 'flags' => 0x000003],
        ['handler' => 'sbtl', 'flags' => 0x000002],
    ]);
});

test('does nothing when the file is missing or not a valid mp4', function (string $contents) {
    Storage::fake();
    Storage::put('broken.mp4', $contents);

    app(ClearMp4SubtitleEnabledFlags::class)->handle(Storage::path('broken.mp4'), [false]);
    app(ClearMp4SubtitleEnabledFlags::class)->handle('/does/not/exist.mp4', [false]);

    expect(Storage::get('broken.mp4'))->toBe($contents);
})->with([
    'plain text' => ['not an mp4'],
    'broken box size' => [pack('N', 3).'ftyp'],
]);

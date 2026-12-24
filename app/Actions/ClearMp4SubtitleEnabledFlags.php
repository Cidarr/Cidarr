<?php

namespace App\Actions;

use Illuminate\Support\Facades\File;
use SplFileObject;

final class ClearMp4SubtitleEnabledFlags
{
    private const int HEADER_SIZE = 8;

    private const int EXTENDED_HEADER_SIZE = 16;

    private const int TKHD_ENABLED_BIT = 0x01;

    /**
     * @param  array<int, bool>  $enabledSubtitles
     */
    public function handle(string $path, array $enabledSubtitles): void
    {
        if (! in_array(false, $enabledSubtitles, true)) {
            return;
        }

        if (! File::isFile($path) || ! File::isWritable($path)) {
            return;
        }

        $file = new SplFileObject($path, 'r+b');
        $fileSize = File::size($path);

        foreach ($this->boxes($file, 0, $fileSize) as $topBox) {
            if ($topBox['type'] !== 'moov') {
                continue;
            }

            $this->patchMoov($file, $topBox['contentStart'], $topBox['end'], $enabledSubtitles);

            return;
        }
    }

    /**
     * @param  array<int, bool>  $enabledSubtitles
     */
    private function patchMoov(SplFileObject $file, int $start, int $end, array $enabledSubtitles): void
    {
        $subtitleIndex = 0;

        foreach ($this->boxes($file, $start, $end) as $box) {
            if ($box['type'] !== 'trak') {
                continue;
            }

            $track = $this->inspectTrack($file, $box['contentStart'], $box['end']);

            if ($track === null || $track['handler'] !== 'sbtl') {
                continue;
            }

            $shouldEnable = $enabledSubtitles[$subtitleIndex] ?? false;
            $subtitleIndex++;

            if ($shouldEnable) {
                continue;
            }

            // ffmpeg marks mov_text tracks enabled in MP4 tkhd flags even with -disposition 0 (https://trac.ffmpeg.org/ticket/9867)
            $file->fseek($track['flagByteOffset']);
            $flagByte = $file->fread(1);

            if ($flagByte === false || strlen($flagByte) !== 1) {
                continue;
            }

            $updated = ord($flagByte) & ~self::TKHD_ENABLED_BIT;

            if ($updated !== ord($flagByte)) {
                $file->fseek($track['flagByteOffset']);
                $file->fwrite(chr($updated));
            }
        }
    }

    /**
     * @return array{handler: string, flagByteOffset: int}|null
     */
    private function inspectTrack(SplFileObject $file, int $start, int $end): ?array
    {
        $flagByteOffset = null;
        $handler = null;

        foreach ($this->boxes($file, $start, $end) as $box) {
            if ($box['type'] === 'tkhd' && $box['end'] - $box['contentStart'] >= 4) {
                $flagByteOffset = $box['contentStart'] + 3;
            }

            if ($box['type'] === 'mdia') {
                $handler = $this->readHandler($file, $box['contentStart'], $box['end']);
            }
        }

        if ($flagByteOffset === null || $handler === null) {
            return null;
        }

        return [
            'handler' => $handler,
            'flagByteOffset' => $flagByteOffset,
        ];
    }

    private function readHandler(SplFileObject $file, int $start, int $end): ?string
    {
        foreach ($this->boxes($file, $start, $end) as $box) {
            if ($box['type'] !== 'hdlr' || $box['end'] - $box['contentStart'] < 12) {
                continue;
            }

            $file->fseek($box['contentStart'] + 8);
            $handler = $file->fread(4);

            return $handler !== false && strlen($handler) === 4 ? $handler : null;
        }

        return null;
    }

    /**
     * @return array<int, array{type: string, contentStart: int, end: int}>
     */
    private function boxes(SplFileObject $file, int $start, int $end): array
    {
        $boxes = [];
        $offset = $start;

        while ($offset + self::HEADER_SIZE <= $end) {
            $file->fseek($offset);
            $header = $file->fread(self::EXTENDED_HEADER_SIZE);

            if ($header === false || strlen($header) < self::HEADER_SIZE) {
                break;
            }

            $type = substr($header, 4, 4);
            $rawSize = $this->uint32($header, 0);
            $headerSize = self::HEADER_SIZE;

            $size = match ($rawSize) {
                0 => $end - $offset,
                1 => strlen($header) === self::EXTENDED_HEADER_SIZE ? $this->uint64($header, 8) : 0,
                default => $rawSize,
            };

            if ($rawSize === 1) {
                $headerSize = self::EXTENDED_HEADER_SIZE;
            }

            if ($size < $headerSize || $offset + $size > $end) {
                break;
            }

            $boxes[] = [
                'type' => $type,
                'contentStart' => $offset + $headerSize,
                'end' => $offset + $size,
            ];

            $offset += $size;
        }

        return $boxes;
    }

    private function uint32(string $bytes, int $offset): int
    {
        /** @var array{1: int} $value */
        $value = unpack('N', $bytes, $offset);

        return $value[1];
    }

    private function uint64(string $bytes, int $offset): int
    {
        /** @var array{1: int} $value */
        $value = unpack('J', $bytes, $offset);

        return $value[1];
    }
}

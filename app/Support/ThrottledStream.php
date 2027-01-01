<?php

namespace App\Support;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Illuminate\Support\Sleep;
use Psr\Http\Message\StreamInterface;

final class ThrottledStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private ?float $startedAt = null;

    private int $bytesRead = 0;

    private StreamInterface $stream;

    public function __construct(StreamInterface $stream, private readonly int $bytesPerSecond)
    {
        $this->stream = $stream;
    }

    public function read(int $length): string
    {
        $this->startedAt ??= microtime(true);
        $ahead = $this->bytesRead / $this->bytesPerSecond - (microtime(true) - $this->startedAt);

        if ($ahead > 0) {
            Sleep::for((int) ($ahead * 1_000_000))->microseconds();
        }

        $data = $this->stream->read($length);
        $this->bytesRead += strlen($data);

        return $data;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->startedAt = null;
        $this->bytesRead = 0;
        $this->stream->seek($offset, $whence);
    }
}

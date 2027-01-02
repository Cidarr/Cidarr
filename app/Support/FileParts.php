<?php

namespace App\Support;

use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\File;
use RuntimeException;

final readonly class FileParts
{
    private const int PART_SIZE = 50 * 1024 ** 2; // Cloudflare refuses a request of more than 100 MB

    private const int STALLED_SECONDS = 120;

    private const int ATTEMPTS = 3;

    private const int RETRY_MILLISECONDS = 2000;

    public function __construct(private PendingRequest $http) {}

    public function send(string $path, string $url): int
    {
        $size = File::size($path);
        $parts = max(1, (int) ceil($size / self::PART_SIZE));

        foreach (range(0, $parts - 1) as $part) {
            $this->attempt(fn () => $this->request()
                ->withBody(new LimitStream(Utils::streamFor(Utils::tryFopen($path, 'r')), self::PART_SIZE, $part * self::PART_SIZE), 'application/octet-stream')
                ->put("{$url}/{$part}")
                ->throw());
        }

        return $parts;
    }

    public function receive(string $url, int $parts, string $path, ?int $size = null): void
    {
        File::delete($path);

        foreach (range(0, $parts - 1) as $part) {
            $this->attempt(function () use ($url, $part, $path): void {
                $file = Utils::tryFopen($path, 'c');
                fseek($file, $part * self::PART_SIZE);

                $this->request()->sink($file)->get("{$url}/{$part}")->throw();
            });
        }

        clearstatcache(true, $path);

        if ($size !== null && File::size($path) !== $size) {
            throw new RuntimeException('The download is not complete.');
        }
    }

    private function request(): PendingRequest
    {
        return (clone $this->http)->timeout(0)->withOptions(['curl' => [
            CURLOPT_LOW_SPEED_LIMIT => 1, // together with LOW_SPEED_TIME: give up when less than 1 byte per second moves for this long
            CURLOPT_LOW_SPEED_TIME => self::STALLED_SECONDS,
        ]]);
    }

    private function attempt(callable $transfer): void
    {
        retry(self::ATTEMPTS, $transfer, self::RETRY_MILLISECONDS);
    }
}

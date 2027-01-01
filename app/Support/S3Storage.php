<?php

namespace App\Support;

use App\Data\LocalFile;
use App\Data\S3Settings;
use App\Data\StoredObject;
use App\Data\UnfinishedUpload;
use App\Exceptions\UploadFailed;
use Aws\Exception\AwsException;
use Aws\S3\Exception\S3Exception;
use Aws\S3\MultipartCopy;
use Aws\S3\S3ClientInterface;
use Closure;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\MimeType;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final readonly class S3Storage
{
    private const int PART_SIZE = 32 * 1024 ** 2;

    private const int MAX_PARTS = 10_000; // S3 accepts at most 10,000 parts per upload

    private const int MAX_COPY_SIZE = 5 * 1024 ** 3; // S3 copies at most 5 GB in one request

    private const int COPY_PART_SIZE = 512 * 1024 ** 2;

    private const int STALLED_SECONDS = 120;

    private const int REQUEST_SECONDS = 600;

    private const string MODIFIED_AT = 'cidarr-mtime';

    private function __construct(
        private S3ClientInterface $client,
        private string $bucket,
    ) {}

    public static function connect(S3Settings $settings, int $timeout = self::REQUEST_SECONDS, int $retries = 3): self
    {
        $config = $settings->diskConfig();
        $disk = Storage::build([
            ...$config,
            'retries' => $retries,
            'http' => [...$config['http'], 'timeout' => $timeout],
        ]);

        return $disk instanceof AwsS3V3Adapter
            ? new self($disk->getClient(), $settings->bucket)
            : throw new RuntimeException('The S3 driver is not available.');
    }

    public function find(string $key): ?StoredObject
    {
        try {
            $object = $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
        } catch (S3Exception $exception) {
            if (in_array($exception->getStatusCode(), [403, 404], true)) { // without permission to list the bucket, Amazon answers 403 instead of 404 for a file that is not there
                return null;
            }

            throw $exception;
        }

        $modifiedAt = new Fluent($object['Metadata'] ?? [])->get(self::MODIFIED_AT);

        return new StoredObject($key, (int) $object['ContentLength'], is_numeric($modifiedAt) ? (int) $modifiedAt : null);
    }

    /**
     * @return Collection<string, int>
     */
    public function sizesIn(string $folder): Collection
    {
        $objects = $this->client->getPaginator('ListObjectsV2', [
            'Bucket' => $this->bucket,
            'Prefix' => $folder !== '' ? Str::finish($folder, '/') : '',
        ])->search('Contents[]');

        $sizes = collect();

        foreach ($objects as $object) {
            $sizes->put((string) $object['Key'], (int) $object['Size']);
        }

        return $sizes;
    }

    public function copy(string $from, string $to, int $size): void
    {
        $destination = ['Bucket' => $this->bucket, 'Key' => $to];

        $size > self::MAX_COPY_SIZE
            ? (new MultipartCopy(
                $this->client,
                ['source_bucket' => $this->bucket, 'source_key' => $from],
                [...$destination, 'part_size' => self::COPY_PART_SIZE],
            ))->copy()
            : $this->client->copyObject([...$destination, 'CopySource' => "/{$this->bucket}/".rawurlencode($from)]);
    }

    public function put(string $key, string $contents): void
    {
        $this->client->putObject(['Bucket' => $this->bucket, 'Key' => $key, 'Body' => $contents]);
    }

    public function read(string $key): string
    {
        return (string) $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $key])['Body'];
    }

    public function delete(string $key): void
    {
        $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);
    }

    /**
     * @param  Closure(UnfinishedUpload): void  $onStarted
     * @param  Closure(int): void  $onProgress
     * @param  Closure(): ?int  $speedLimit
     */
    public function upload(LocalFile $file, string $key, ?UnfinishedUpload $unfinished, Closure $onStarted, Closure $onProgress, Closure $speedLimit): StoredObject
    {
        $file->size > self::PART_SIZE
            ? $this->uploadInParts($file, $key, $unfinished, $onStarted, $onProgress, $speedLimit)
            : $this->client->putObject([
                ...$this->newObject($file, $key),
                ...$this->body($file, 0, $file->size, $speedLimit()),
                '@http' => $this->transferOptions($onProgress, 0),
            ]);

        return new StoredObject($key, $file->size, $file->modifiedAt);
    }

    public function abandon(UnfinishedUpload $unfinished): void
    {
        try {
            $this->client->abortMultipartUpload([
                'Bucket' => $this->bucket,
                'Key' => $unfinished->key,
                'UploadId' => $unfinished->uploadId,
            ]);
        } catch (S3Exception $exception) {
            if ($exception->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $exception;
            }
        }
    }

    /**
     * @param  Closure(UnfinishedUpload): void  $onStarted
     * @param  Closure(int): void  $onProgress
     * @param  Closure(): ?int  $speedLimit
     */
    private function uploadInParts(LocalFile $file, string $key, ?UnfinishedUpload $unfinished, Closure $onStarted, Closure $onProgress, Closure $speedLimit): void
    {
        $finishedParts = $unfinished !== null ? $this->finishedParts($unfinished) : null;

        if ($unfinished === null || $finishedParts === null) {
            $unfinished = $this->start($file, $key);
            $finishedParts = collect();
            $onStarted($unfinished);
        }

        $upload = ['Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $unfinished->uploadId];
        $parts = [];

        foreach (range(1, (int) ceil($file->size / $unfinished->partSize)) as $number) {
            if ($finishedParts->has($number)) {
                $parts[] = ['PartNumber' => $number, 'ETag' => $finishedParts->get($number)];

                continue;
            }

            $offset = ($number - 1) * $unfinished->partSize;
            $length = min($unfinished->partSize, $file->size - $offset);
            $onProgress($offset);

            $parts[] = [
                'PartNumber' => $number,
                'ETag' => $this->client->uploadPart([
                    ...$upload,
                    'PartNumber' => $number,
                    ...$this->body($file, $offset, $length, $speedLimit()),
                    '@http' => $this->transferOptions($onProgress, $offset),
                ])['ETag'],
            ];
        }

        $onProgress($file->size);

        if (! $file->isUnchanged()) {
            throw new UploadFailed('The file changed while it was being uploaded.');
        }

        $this->client->completeMultipartUpload([...$upload, 'MultipartUpload' => ['Parts' => $parts]]);
    }

    private function start(LocalFile $file, string $key): UnfinishedUpload
    {
        $megabyte = 1024 ** 2;
        $partSize = max(self::PART_SIZE, (int) ceil($file->size / self::MAX_PARTS / $megabyte) * $megabyte);
        $created = $this->client->createMultipartUpload($this->newObject($file, $key));

        return new UnfinishedUpload($key, (string) $created['UploadId'], $file->size, $file->modifiedAt, $partSize);
    }

    /**
     * @return Collection<int, string>|null
     */
    private function finishedParts(UnfinishedUpload $unfinished): ?Collection
    {
        try {
            $parts = $this->client->getPaginator('ListParts', [
                'Bucket' => $this->bucket,
                'Key' => $unfinished->key,
                'UploadId' => $unfinished->uploadId,
            ])->search('Parts[]');

            $finished = collect();

            foreach ($parts as $part) {
                $finished->put((int) $part['PartNumber'], (string) $part['ETag']);
            }

            return $finished;
        } catch (AwsException $exception) {
            if ($exception->getAwsErrorCode() === 'NoSuchUpload') {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function newObject(LocalFile $file, string $key): array
    {
        return [
            'Bucket' => $this->bucket,
            'Key' => $key,
            'ContentType' => MimeType::fromFilename($key) ?? (Str::endsWith($key, ['.ass', '.ssa']) ? 'text/x-ssa' : 'application/octet-stream'),
            'Metadata' => [self::MODIFIED_AT => (string) $file->modifiedAt],
        ];
    }

    /**
     * @return array{Body: StreamInterface, ContentSHA256: string}
     */
    private function body(LocalFile $file, int $offset, int $length, ?int $bytesPerSecond): array
    {
        $part = new LimitStream(Utils::streamFor(Utils::tryFopen($file->path, 'r')), $length, $offset);

        return [
            'Body' => $bytesPerSecond !== null ? new ThrottledStream($part, $bytesPerSecond) : $part,
            'ContentSHA256' => Utils::hash($part, 'sha256'), // without it the SDK reads the body once more to sign it, which would count towards the speed limit
        ];
    }

    /**
     * @param  Closure(int): void  $onProgress
     * @return array<string, mixed>
     */
    private function transferOptions(Closure $onProgress, int $offset): array
    {
        return [
            'timeout' => 0,
            'progress' => function (int $downloadSize, int $downloaded, int $uploadSize, int $uploaded) use ($onProgress, $offset): void {
                $onProgress($offset + $uploaded);
            },
            'curl' => [
                CURLOPT_LOW_SPEED_LIMIT => 1, // together with LOW_SPEED_TIME: give up when less than 1 byte per second moves for this long
                CURLOPT_LOW_SPEED_TIME => self::STALLED_SECONDS,
            ],
        ];
    }
}

<?php

namespace App\Actions;

use App\Data\S3Settings;
use App\Exceptions\ServiceConnectionFailed;
use App\Support\S3Storage;
use Aws\Exception\AwsException;
use Closure;
use Illuminate\Support\Str;

final readonly class TestS3Connection
{
    private const string CONTENTS = 'Cidarr connection test';

    private const int TIMEOUT = 15;

    public function __construct(private ExplainS3Error $explainS3Error) {}

    public function handle(S3Settings $settings): void
    {
        $storage = S3Storage::connect($settings, self::TIMEOUT, retries: 0);
        $key = collect([$settings->folder, '.cidarr-test-'.Str::random(16)])->filter()->join('/');

        $this->attempt($settings, 'add', fn () => $storage->put($key, self::CONTENTS));

        $contents = $this->readAndDelete($settings, $storage, $key);

        if ($contents !== self::CONTENTS) {
            throw new ServiceConnectionFailed("{$settings->address()} answered, but not like S3 storage does. Check the address.");
        }
    }

    private function readAndDelete(S3Settings $settings, S3Storage $storage, string $key): string
    {
        try {
            return $this->attempt($settings, 'read', fn (): string => $storage->read($key));
        } finally {
            $this->attempt($settings, 'delete', fn () => $storage->delete($key));
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    private function attempt(S3Settings $settings, string $verb, Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (AwsException $exception) {
            throw new ServiceConnectionFailed($this->explainS3Error->handle($settings, $exception, $verb, 'a test file'), previous: $exception);
        }
    }
}

<?php

namespace App\Support;

use App\Data\DockerImage;
use App\Data\ProxySettings;
use App\Exceptions\ServiceConnectionFailed;
use Closure;
use Illuminate\Http\Client\Batch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Fluent;
use Throwable;

final readonly class CloudEncoder
{
    private const string APP = 'cidarr-cloud';

    private const int COPIES = 6;

    private const int COPY_SECONDS = 300;

    private const int ATTEMPTS = 3;

    private const int RETRY_MILLISECONDS = 1000;

    public function __construct(
        private string $url,
        #[\SensitiveParameter] private string $apiKey,
    ) {}

    public function version(): ?string
    {
        if ($this->url === '') {
            return null;
        }

        try {
            $worker = $this->http()->get('/')->fluent();
        } catch (ConnectionException) {
            return null;
        }

        return $worker->get('app') === self::APP ? $worker->string('version')->toString() : null;
    }

    /**
     * @param  Closure(int): void  $onCopied
     */
    public function copyImage(string $repository, DockerImage $image, CloudflareRegistry $registry, Closure $onCopied): void
    {
        $copied = 0;
        $problem = null;

        Http::batch(fn (Batch $batch) => collect($image->parts)->each(fn (int $size, string $digest) => $this
            ->configure($batch->as($digest))
            ->timeout(self::COPY_SECONDS)
            ->retry(self::ATTEMPTS, self::RETRY_MILLISECONDS, throw: false)
            ->post('/image', [
                'repository' => $repository,
                'digest' => $digest,
                'size' => $size,
                'target' => $registry->url(),
                'authorization' => $registry->authorization(),
            ])))
            ->concurrency(self::COPIES)
            ->progress(function (Batch $batch, int|string $digest) use ($image, $onCopied, &$copied): void {
                $onCopied($copied += $image->parts[$digest] ?? 0);
            })
            ->catch(function (Batch $batch, int|string $digest, Response|Throwable $result) use (&$problem): void {
                $problem ??= $result instanceof Response
                    ? $result->json('error') ?? "the Worker answered with HTTP {$result->status()}."
                    : $result->getMessage();
            })
            ->send();

        if ($problem !== null) {
            throw new ServiceConnectionFailed("Copying Cidarr's image failed: {$problem}");
        }
    }

    public function clear(): void
    {
        $this->request()->delete('/jobs');
    }

    public function send(string $job, int $scene, string $path): int
    {
        return new FileParts($this->http())->send($path, $this->path($job, $scene));
    }

    /**
     * @param  array{vcpu: int, memoryMib: int, diskMb: int}  $instance
     * @param  array<string, mixed>  $instructions
     */
    public function start(string $job, int $scene, array $instance, array $instructions): void
    {
        $this->request()->post($this->path($job, $scene), ['instance' => $instance, 'instructions' => $instructions]);
    }

    /**
     * @return array<int, Fluent<string, mixed>>
     */
    public function reports(string $job): array
    {
        return $this->http()->get($this->path($job))->throw()->fluent()->collect('reports')
            ->map(fn (array $report): Fluent => new Fluent($report))
            ->all();
    }

    public function receive(string $job, int $scene, int $parts, int $size, string $path): void
    {
        new FileParts($this->http())->receive($this->path($job, $scene), $parts, $path, $size);
    }

    public function forget(string $job, ?int $scene = null): void
    {
        $this->request()->delete($this->path($job, $scene));
    }

    private function path(string $job, ?int $scene = null): string
    {
        return $scene === null ? "/jobs/{$job}" : "/jobs/{$job}/{$scene}";
    }

    private function request(): PendingRequest
    {
        return $this->http()->retry(self::ATTEMPTS, self::RETRY_MILLISECONDS);
    }

    private function http(): PendingRequest
    {
        return $this->configure(Http::createPendingRequest());
    }

    private function configure(PendingRequest $request): PendingRequest
    {
        $proxy = ProxySettings::current()->proxyUrlFor($this->url);

        return $request
            ->baseUrl($this->url)
            ->withHeader('X-Api-Key', $this->apiKey)
            ->withUserAgent('Cidarr')
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(30)
            ->withOptions($proxy === null ? [] : ['proxy' => $proxy]);
    }
}

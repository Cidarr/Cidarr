<?php

namespace App\Support;

use App\Data\DockerImage;
use App\Data\ProxySettings;
use App\Exceptions\ServiceConnectionFailed;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final readonly class CloudflareRegistry
{
    public const string HOST = 'registry.cloudflare.com';

    public function __construct(
        private string $repository,
        private string $username,
        #[\SensitiveParameter] private string $password,
    ) {}

    public function url(): string
    {
        return 'https://'.self::HOST."/v2/{$this->repository}";
    }

    public function authorization(): string
    {
        return 'Basic '.base64_encode("{$this->username}:{$this->password}");
    }

    public function reference(DockerImage $image): string
    {
        return self::HOST."/{$this->repository}@{$image->digest}";
    }

    public function has(DockerImage $image): bool
    {
        return $this->attempt(fn (): bool => $this->http()->accept($image->mediaType)->head("/manifests/{$image->digest}")->successful());
    }

    public function add(DockerImage $image): void
    {
        $this->attempt(fn () => $this->http()->withBody($image->manifest, $image->mediaType)->put("/manifests/{$this->tagOf($image)}")->throw());
    }

    public function deleteAllExcept(?DockerImage $image = null): void
    {
        $this->attempt(fn () => $this->tags()
            ->reject(fn (string $existing): bool => $image !== null && $existing === $this->tagOf($image))
            ->each(fn (string $existing) => $this->http()->delete("/manifests/{$existing}")->throwIf(fn (Response $response): bool => $response->failed() && ! $response->notFound())));
    }

    private function tagOf(DockerImage $image): string
    {
        return Str::after($image->digest, ':');
    }

    /**
     * @return Collection<int, string>
     */
    private function tags(): Collection
    {
        $response = $this->http()->get('/tags/list');

        return $response->notFound() ? collect() : $response->throw()->collect('tags')->values();
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $request
     * @return TResult
     */
    private function attempt(callable $request): mixed
    {
        try {
            return $request();
        } catch (HttpClientException $exception) {
            throw new ServiceConnectionFailed("Cloudflare's image registry doesn't work as expected: {$exception->getMessage()}", previous: $exception);
        }
    }

    private function http(): PendingRequest
    {
        $proxy = ProxySettings::current()->proxyUrlFor($this->url());

        return Http::baseUrl($this->url())
            ->withBasicAuth($this->username, $this->password)
            ->withUserAgent('Cidarr')
            ->connectTimeout(10)
            ->timeout(30)
            ->withOptions($proxy === null ? [] : ['proxy' => $proxy]);
    }
}

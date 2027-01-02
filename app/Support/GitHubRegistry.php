<?php

namespace App\Support;

use App\Data\DockerImage;
use App\Data\ProxySettings;
use App\Exceptions\ServiceConnectionFailed;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Fluent;

final readonly class GitHubRegistry
{
    private const string URL = 'https://ghcr.io';

    private const string IMAGE_LIST = 'application/vnd.oci.image.index.v1+json';

    private const string IMAGE = 'application/vnd.oci.image.manifest.v1+json';

    private const string ARCHITECTURE = 'amd64'; // the only one Cloudflare's containers run

    public function __construct(public string $repository) {}

    public function latestDigest(string $tag): string
    {
        return $this->attempt(function () use ($tag): string {
            $digest = $this->http()->accept(self::IMAGE_LIST)->get("/manifests/{$tag}")->throw()->collect('manifests')
                ->map(fn (array $manifest): Fluent => new Fluent($manifest))
                ->first(fn (Fluent $manifest): bool => $manifest->get('platform.architecture') === self::ARCHITECTURE)
                ?->string('digest')->toString();

            if ($digest === null) {
                throw new ServiceConnectionFailed('GitHub has no image of Cidarr that Cloudflare can run.');
            }

            return $digest;
        });
    }

    public function image(string $digest): DockerImage
    {
        return $this->attempt(fn (): DockerImage => $this->toImage($digest, $this->http()->accept(self::IMAGE)->get("/manifests/{$digest}")->throw()));
    }

    private function toImage(string $digest, Response $response): DockerImage
    {
        $manifest = $response->fluent();

        return new DockerImage(
            digest: $digest,
            mediaType: self::IMAGE,
            manifest: $response->body(),
            parts: $manifest->collect('layers')
                ->push($manifest->array('config'))
                ->unique('digest')
                ->mapWithKeys(fn (array $part): array => [(string) $part['digest'] => (int) $part['size']])
                ->all(),
        );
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
            throw new ServiceConnectionFailed("Cidarr couldn't find its image on GitHub: {$exception->getMessage()}", previous: $exception);
        }
    }

    private function http(): PendingRequest
    {
        $token = $this->request(self::URL)
            ->get('/token', ['service' => 'ghcr.io', 'scope' => "repository:{$this->repository}:pull"])
            ->throw()
            ->fluent()
            ->string('token')
            ->toString();

        return $this->request(self::URL."/v2/{$this->repository}")->withToken($token);
    }

    private function request(string $url): PendingRequest
    {
        $proxy = ProxySettings::current()->proxyUrlFor($url);

        return Http::baseUrl($url)
            ->withUserAgent('Cidarr')
            ->connectTimeout(10)
            ->timeout(20)
            ->withOptions($proxy === null ? [] : ['proxy' => $proxy]);
    }
}

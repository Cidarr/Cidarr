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

final readonly class DockerHub
{
    private const string URL = 'https://registry-1.docker.io';

    private const string IMAGE_LIST = 'application/vnd.oci.image.index.v1+json';

    private const string IMAGE = 'application/vnd.oci.image.manifest.v1+json';

    private const string ARCHITECTURE = 'amd64'; // the only one Cloudflare's containers run

    public function __construct(public string $repository) {}

    public function digest(string $tag): string
    {
        return $this->attempt(fn (): string => $this->http()->accept(self::IMAGE_LIST)->head("/manifests/{$tag}")->throw()->header('Docker-Content-Digest'));
    }

    public function image(string $tag): DockerImage
    {
        return $this->attempt(function () use ($tag): DockerImage {
            $http = $this->http();
            $digest = $http->accept(self::IMAGE_LIST)->get("/manifests/{$tag}")->throw()->collect('manifests')
                ->map(fn (array $manifest): Fluent => new Fluent($manifest))
                ->first(fn (Fluent $manifest): bool => $manifest->get('platform.architecture') === self::ARCHITECTURE)
                ?->string('digest')->toString();

            if ($digest === null) {
                throw new ServiceConnectionFailed('Docker Hub has no image of this version of Cidarr that Cloudflare can run.');
            }

            return $this->toImage($digest, $http->replaceHeaders(['Accept' => self::IMAGE])->get("/manifests/{$digest}")->throw());
        });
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
            throw new ServiceConnectionFailed("Cidarr couldn't find its image on Docker Hub: {$exception->getMessage()}", previous: $exception);
        }
    }

    private function http(): PendingRequest
    {
        $token = $this->request('https://auth.docker.io')
            ->get('/token', ['service' => 'registry.docker.io', 'scope' => "repository:{$this->repository}:pull"])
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

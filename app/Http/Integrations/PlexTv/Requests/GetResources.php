<?php

namespace App\Http\Integrations\PlexTv\Requests;

use App\Data\PlexServerAddress;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Saloon\Enums\Method;
use Saloon\Http\Auth\HeaderAuthenticator;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetResources extends Request
{
    protected Method $method = Method::GET;

    public function __construct(#[\SensitiveParameter] private readonly string $token) {}

    public function resolveEndpoint(): string
    {
        return '/resources';
    }

    protected function defaultAuth(): HeaderAuthenticator
    {
        return new HeaderAuthenticator($this->token, 'X-Plex-Token');
    }

    /**
     * @return array<string, string>
     */
    protected function defaultQuery(): array
    {
        return ['includeHttps' => '1']; // without this, plex.tv leaves out the HTTPS address of each server
    }

    /**
     * @return Collection<int, PlexServerAddress>
     */
    public function createDtoFromResponse(Response $response): Collection
    {
        return collect($response->array())
            ->map(fn (mixed $resource): Fluent => new Fluent(is_array($resource) ? $resource : []))
            ->filter(fn (Fluent $resource): bool => $resource->boolean('owned') && Str::contains($resource->string('provides')->toString(), 'server'))
            ->flatMap(fn (Fluent $server): Collection => $server->collect('connections')
                ->map(fn (mixed $connection): Fluent => new Fluent(is_array($connection) ? $connection : []))
                ->reject(fn (Fluent $connection): bool => $connection->boolean('relay'))
                ->map(fn (Fluent $connection): PlexServerAddress => PlexServerAddress::fromJson($server->string('name')->toString(), $connection)))
            ->sortByDesc('isLocal')
            ->unique('url')
            ->values();
    }
}

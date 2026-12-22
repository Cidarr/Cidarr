<?php

namespace App\Http\Integrations\Arr\Requests;

use Illuminate\Support\Str;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetTags extends Request
{
    protected Method $method = Method::GET;

    public function __construct(private readonly string $apiVersion) {}

    public function resolveEndpoint(): string
    {
        return "/api/{$this->apiVersion}/tag";
    }

    /**
     * @return array<int, string>
     */
    public function createDtoFromResponse(Response $response): array
    {
        return collect($response->array())
            ->filter(fn (mixed $tag): bool => is_array($tag) && is_numeric($tag['id'] ?? null) && is_string($tag['label'] ?? null))
            ->mapWithKeys(fn (array $tag): array => [
                (int) $tag['id'] => Str::lower(Str::trim((string) $tag['label'])),
            ])
            ->filter(fn (string $label): bool => $label !== '')
            ->all();
    }
}

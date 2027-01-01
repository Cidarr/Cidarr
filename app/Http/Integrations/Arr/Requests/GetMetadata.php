<?php

namespace App\Http\Integrations\Arr\Requests;

use App\Data\ArrMetadata;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetMetadata extends Request
{
    protected Method $method = Method::GET;

    /**
     * @param  'movie'|'series'|'episode'  $type
     */
    public function __construct(
        private readonly string $apiVersion,
        private readonly string $type,
        private readonly int $id,
    ) {}

    public function resolveEndpoint(): string
    {
        return "/api/{$this->apiVersion}/{$this->type}/{$this->id}";
    }

    /**
     * @return array<string, string>
     */
    protected function defaultQuery(): array
    {
        return $this->type === 'series' ? ['includeSeasonImages' => 'true'] : [];
    }

    public function createDtoFromResponse(Response $response): ArrMetadata
    {
        return ArrMetadata::fromJson(new Fluent($response->array()));
    }
}

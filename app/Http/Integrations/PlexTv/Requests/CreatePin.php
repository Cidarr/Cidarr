<?php

namespace App\Http\Integrations\PlexTv\Requests;

use App\Data\PlexPin;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class CreatePin extends Request
{
    protected Method $method = Method::POST;

    public function resolveEndpoint(): string
    {
        return '/pins';
    }

    /**
     * @return array<string, string>
     */
    protected function defaultQuery(): array
    {
        return ['strong' => 'true']; // plex.tv then gives a long code, which its sign-in page requires
    }

    public function createDtoFromResponse(Response $response): PlexPin
    {
        return PlexPin::fromJson(new Fluent($response->array()));
    }
}

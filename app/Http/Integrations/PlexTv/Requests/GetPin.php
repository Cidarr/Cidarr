<?php

namespace App\Http\Integrations\PlexTv\Requests;

use App\Data\PlexPin;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetPin extends Request
{
    protected Method $method = Method::GET;

    public function __construct(private readonly int $pinId) {}

    public function resolveEndpoint(): string
    {
        return "/pins/{$this->pinId}";
    }

    public function createDtoFromResponse(Response $response): PlexPin
    {
        return PlexPin::fromJson(new Fluent($response->array()));
    }
}

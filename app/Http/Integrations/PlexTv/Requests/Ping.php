<?php

namespace App\Http\Integrations\PlexTv\Requests;

use Saloon\Enums\Method;
use Saloon\Http\Auth\HeaderAuthenticator;
use Saloon\Http\Request;
use Saloon\Http\Response;

class Ping extends Request
{
    protected Method $method = Method::GET;

    public function __construct(#[\SensitiveParameter] private readonly string $token) {}

    public function resolveEndpoint(): string
    {
        return '/ping';
    }

    protected function defaultAuth(): HeaderAuthenticator
    {
        return new HeaderAuthenticator($this->token, 'X-Plex-Token');
    }

    public function createDtoFromResponse(Response $response): bool
    {
        return $response->successful();
    }
}

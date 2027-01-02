<?php

namespace App\Http\Integrations\Plex\Requests;

use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class RefreshSection extends Request
{
    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $sectionId,
        private readonly string $folder,
    ) {}

    public function resolveEndpoint(): string
    {
        return "/library/sections/{$this->sectionId}/refresh";
    }

    /**
     * @return array<string, string>
     */
    protected function defaultQuery(): array
    {
        return ['path' => $this->folder];
    }

    public function createDtoFromResponse(Response $response): bool
    {
        return $response->successful();
    }
}

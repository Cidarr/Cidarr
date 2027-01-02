<?php

namespace App\Http\Integrations\MediaBrowser\Requests;

use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class RefreshItem extends Request
{
    protected Method $method = Method::POST;

    public function __construct(private readonly string $itemId) {}

    public function resolveEndpoint(): string
    {
        return "/Items/{$this->itemId}/Refresh";
    }

    /**
     * @return array<string, string>
     */
    protected function defaultQuery(): array
    {
        return [
            'MetadataRefreshMode' => 'FullRefresh', // the lighter modes skip a file whose modification date is unchanged
            'ImageRefreshMode' => 'Default',
            'ReplaceAllMetadata' => 'false', // keeps the titles and descriptions that users edited
            'ReplaceAllImages' => 'false',
        ];
    }

    public function createDtoFromResponse(Response $response): bool
    {
        return $response->successful();
    }
}

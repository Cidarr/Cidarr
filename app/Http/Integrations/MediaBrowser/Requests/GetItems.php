<?php

namespace App\Http\Integrations\MediaBrowser\Requests;

use App\Data\MediaServerItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetItems extends Request
{
    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $parentId,
        private readonly bool $recursive = false,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/Items';
    }

    /**
     * @return array<string, string>
     */
    protected function defaultQuery(): array
    {
        return [
            'ParentId' => $this->parentId,
            'Recursive' => $this->recursive ? 'true' : 'false',
            'Fields' => 'Path',
        ];
    }

    /**
     * @return Collection<int, MediaServerItem>
     */
    public function createDtoFromResponse(Response $response): Collection
    {
        return new Fluent($response->array())
            ->collect('Items')
            ->map(fn (mixed $item): Fluent => new Fluent(is_array($item) ? $item : []))
            ->map(fn (Fluent $item): MediaServerItem => new MediaServerItem($item->string('Id')->toString(), $item->string('Path')->toString()))
            ->values();
    }
}

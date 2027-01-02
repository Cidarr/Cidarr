<?php

namespace App\Http\Integrations\MediaBrowser\Requests;

use App\Data\MediaServerLibraryFolder;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use JsonException;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetVirtualFolders extends Request
{
    protected Method $method = Method::GET;

    public function resolveEndpoint(): string
    {
        return '/Library/VirtualFolders';
    }

    /**
     * @return Collection<int, MediaServerLibraryFolder>
     */
    public function createDtoFromResponse(Response $response): Collection
    {
        $libraries = collect($response->array())->map(fn (mixed $library): Fluent => new Fluent(is_array($library) ? $library : []));

        throw_unless($libraries->every(fn (Fluent $library): bool => $library->has('Locations')), JsonException::class, 'Not an answer from Jellyfin or Emby.');

        return $libraries
            ->flatMap(fn (Fluent $library): Collection => $library->collect('Locations')
                ->map(fn (mixed $path): MediaServerLibraryFolder => new MediaServerLibraryFolder($library->string('ItemId')->toString(), (string) $path)))
            ->values();
    }
}

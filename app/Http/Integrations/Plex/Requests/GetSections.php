<?php

namespace App\Http\Integrations\Plex\Requests;

use App\Data\MediaServerLibraryFolder;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use JsonException;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetSections extends Request
{
    protected Method $method = Method::GET;

    public function resolveEndpoint(): string
    {
        return '/library/sections';
    }

    /**
     * @return Collection<int, MediaServerLibraryFolder>
     */
    public function createDtoFromResponse(Response $response): Collection
    {
        $sections = new Fluent($response->array());

        throw_unless($sections->has('MediaContainer'), JsonException::class, 'Not an answer from Plex.');

        return $sections
            ->collect('MediaContainer.Directory')
            ->map(fn (mixed $section): Fluent => new Fluent(is_array($section) ? $section : []))
            ->flatMap(fn (Fluent $section): Collection => $section->collect('Location')
                ->pluck('path')
                ->map(fn (mixed $path): MediaServerLibraryFolder => new MediaServerLibraryFolder($section->string('key')->toString(), (string) $path)))
            ->values();
    }
}

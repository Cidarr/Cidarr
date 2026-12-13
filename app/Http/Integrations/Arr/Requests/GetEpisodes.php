<?php

namespace App\Http\Integrations\Arr\Requests;

use App\Data\ArrEpisode;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetEpisodes extends Request
{
    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $apiVersion,
        private readonly int $seriesId,
    ) {}

    public function resolveEndpoint(): string
    {
        return "/api/{$this->apiVersion}/episode";
    }

    /**
     * @return array<string, int>
     */
    protected function defaultQuery(): array
    {
        return ['seriesId' => $this->seriesId];
    }

    /**
     * @return Collection<int, ArrEpisode>
     */
    public function createDtoFromResponse(Response $response): Collection
    {
        return collect($response->array())
            ->filter(fn (mixed $episode): bool => is_array($episode))
            ->map(fn (array $episode): ArrEpisode => ArrEpisode::fromJson(new Fluent($episode)))
            ->filter(fn (ArrEpisode $episode): bool => $episode->arrId > 0)
            ->values();
    }
}

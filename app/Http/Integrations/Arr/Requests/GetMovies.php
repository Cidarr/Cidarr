<?php

namespace App\Http\Integrations\Arr\Requests;

use App\Data\ArrMovie;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetMovies extends Request
{
    protected Method $method = Method::GET;

    public function __construct(private readonly string $apiVersion) {}

    public function resolveEndpoint(): string
    {
        return "/api/{$this->apiVersion}/movie";
    }

    /**
     * @return Collection<int, ArrMovie>
     */
    public function createDtoFromResponse(Response $response): Collection
    {
        return collect($response->array())
            ->filter(fn (mixed $movie): bool => is_array($movie))
            ->map(fn (array $movie): ArrMovie => ArrMovie::fromJson(new Fluent($movie)))
            ->filter(fn (ArrMovie $movie): bool => $movie->arrId > 0)
            ->values();
    }
}

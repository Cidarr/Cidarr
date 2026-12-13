<?php

namespace App\Http\Integrations\Arr\Requests;

use App\Data\ArrSeries;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetSeries extends Request
{
    protected Method $method = Method::GET;

    public function __construct(private readonly string $apiVersion) {}

    public function resolveEndpoint(): string
    {
        return "/api/{$this->apiVersion}/series";
    }

    /**
     * @return Collection<int, ArrSeries>
     */
    public function createDtoFromResponse(Response $response): Collection
    {
        return collect($response->array())
            ->filter(fn (mixed $series): bool => is_array($series))
            ->map(fn (array $series): ArrSeries => ArrSeries::fromJson(new Fluent($series)))
            ->filter(fn (ArrSeries $series): bool => $series->arrId > 0)
            ->values();
    }
}

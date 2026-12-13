<?php

namespace App\Http\Integrations\Arr\Requests;

use App\Data\ArrMediaFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetEpisodeFiles extends Request
{
    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $apiVersion,
        private readonly int $seriesId,
    ) {}

    public function resolveEndpoint(): string
    {
        return "/api/{$this->apiVersion}/episodefile";
    }

    /**
     * @return array<string, int>
     */
    protected function defaultQuery(): array
    {
        return ['seriesId' => $this->seriesId];
    }

    /**
     * @return Collection<int, ArrMediaFile>
     */
    public function createDtoFromResponse(Response $response): Collection
    {
        return collect($response->array())
            ->filter(fn (mixed $file): bool => is_array($file))
            ->map(fn (array $file): ?ArrMediaFile => ArrMediaFile::fromJson(new Fluent($file)))
            ->filter()
            ->values();
    }
}

<?php

namespace App\Http\Integrations\MediaBrowser\Requests;

use Illuminate\Support\Collection;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Saloon\Traits\Body\HasJsonBody;

class ReportUpdatedMedia extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    /**
     * @param  Collection<string, string>  $updateTypes
     */
    public function __construct(private readonly Collection $updateTypes) {}

    public function resolveEndpoint(): string
    {
        return '/Library/Media/Updated';
    }

    /**
     * @return array{Updates: array<int, array{Path: string, UpdateType: string}>}
     */
    protected function defaultBody(): array
    {
        return [
            'Updates' => $this->updateTypes
                ->map(fn (string $updateType, string $path): array => ['Path' => $path, 'UpdateType' => $updateType])
                ->values()
                ->all(),
        ];
    }

    public function createDtoFromResponse(Response $response): bool
    {
        return $response->successful();
    }
}

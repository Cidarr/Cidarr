<?php

namespace App\Http\Integrations\Arr\Requests;

use App\Data\ArrNamingConfig;
use App\Enums\ArrType;
use Illuminate\Support\Fluent;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetNamingConfig extends Request
{
    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $apiVersion,
        private readonly ArrType $type,
    ) {}

    public function resolveEndpoint(): string
    {
        return "/api/{$this->apiVersion}/config/naming";
    }

    public function createDtoFromResponse(Response $response): ArrNamingConfig
    {
        $data = new Fluent($response->array());

        if ($this->type === ArrType::Radarr) {
            return new ArrNamingConfig(
                renamesFiles: $data->boolean('renameMovies'),
                formats: collect([
                    $data->string('standardMovieFormat')->value(),
                    $data->string('movieFolderFormat')->value(),
                ])->filter(fn (string $format): bool => $format !== '')->values()->all(),
            );
        }

        return new ArrNamingConfig(
            renamesFiles: $data->boolean('renameEpisodes'),
            formats: collect([
                $data->string('standardEpisodeFormat')->value(),
                $data->string('dailyEpisodeFormat')->value(),
                $data->string('animeEpisodeFormat')->value(),
                $data->string('seriesFolderFormat')->value(),
            ])->filter(fn (string $format): bool => $format !== '')->values()->all(),
        );
    }
}

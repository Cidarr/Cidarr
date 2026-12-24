<?php

namespace App\Actions;

use App\Data\ArrNamingConfig;
use App\Data\HealthCheck;
use App\Enums\HealthCheckResult;
use App\Http\Integrations\Arr\ArrConnector;
use App\Http\Integrations\Arr\Requests\GetNamingConfig;
use App\Models\ArrConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

final class CheckArrSettings
{
    /**
     * @return Collection<int, HealthCheck>
     */
    public function handle(ArrConnection $connection, string $apiVersion, string $link): Collection
    {
        try {
            $connector = new ArrConnector($connection->url, $connection->api_key);
            /** @var ArrNamingConfig $naming */
            $naming = $connector->send(new GetNamingConfig($apiVersion, $connection->type))->dtoOrFail();
        } catch (Throwable) {
            return collect([]);
        }

        $tokens = $naming->mediaInfoTokens();

        if ($tokens === []) {
            return collect([]);
        }

        $label = $connection->type->label();
        $tokenList = collect($tokens)->join(', ');

        return collect([
            new HealthCheck(
                HealthCheckResult::Warning,
                "{$connection->name} includes MediaInfo ".Str::plural('token', count($tokens))." ({$tokenList}) in its file naming format. After Cidarr converts a file, those tags in the filename go stale and renaming can cause Custom Formats to re-download the original release. Remove MediaInfo tokens in {$label} under Settings → Media Management.",
                $link,
            ),
        ]);
    }
}

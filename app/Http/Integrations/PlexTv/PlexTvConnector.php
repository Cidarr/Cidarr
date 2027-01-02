<?php

namespace App\Http\Integrations\PlexTv;

use App\Data\ProxySettings;
use App\Support\PlexAccount;
use Saloon\Http\Connector;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Saloon\Traits\Plugins\HasTimeout;

class PlexTvConnector extends Connector
{
    use AcceptsJson;
    use AlwaysThrowOnErrors;
    use HasTimeout;

    protected int $connectTimeout = 5;

    protected int $requestTimeout = 15;

    public function resolveBaseUrl(): string
    {
        return 'https://plex.tv/api/v2';
    }

    /**
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        return PlexAccount::clientHeaders();
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultConfig(): array
    {
        $proxy = ProxySettings::current()->proxyUrlFor($this->resolveBaseUrl());

        return $proxy !== null ? ['proxy' => $proxy] : [];
    }
}

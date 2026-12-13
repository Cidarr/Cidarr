<?php

namespace App\Http\Integrations\GitHub;

use App\Data\ProxySettings;
use Saloon\Http\Connector;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Saloon\Traits\Plugins\HasTimeout;

class GitHubConnector extends Connector
{
    use AcceptsJson;
    use AlwaysThrowOnErrors;
    use HasTimeout;

    protected int $connectTimeout = 5;

    protected int $requestTimeout = 15;

    public function resolveBaseUrl(): string
    {
        return 'https://api.github.com';
    }

    /**
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        return [
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'Cidarr',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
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

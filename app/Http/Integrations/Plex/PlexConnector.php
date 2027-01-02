<?php

namespace App\Http\Integrations\Plex;

use App\Data\ProxySettings;
use App\Enums\CertificateValidation;
use App\Support\PlexAccount;
use Saloon\Http\Auth\HeaderAuthenticator;
use Saloon\Http\Connector;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Saloon\Traits\Plugins\HasTimeout;

class PlexConnector extends Connector
{
    use AcceptsJson;
    use AlwaysThrowOnErrors;
    use HasTimeout;

    protected int $connectTimeout = 5;

    protected int $requestTimeout = 15;

    public function __construct(
        protected readonly string $url,
        #[\SensitiveParameter] protected readonly string $token,
    ) {}

    public function resolveBaseUrl(): string
    {
        return $this->url;
    }

    protected function defaultAuth(): HeaderAuthenticator
    {
        return new HeaderAuthenticator($this->token, 'X-Plex-Token');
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
        $proxy = ProxySettings::current()->proxyUrlFor($this->url);

        return [
            'verify' => CertificateValidation::current()->shouldVerify($this->url),
            ...($proxy !== null ? ['proxy' => $proxy] : []),
        ];
    }
}

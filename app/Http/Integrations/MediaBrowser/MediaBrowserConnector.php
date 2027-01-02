<?php

namespace App\Http\Integrations\MediaBrowser;

use App\Data\ProxySettings;
use App\Enums\CertificateValidation;
use Saloon\Http\Auth\HeaderAuthenticator;
use Saloon\Http\Connector;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Saloon\Traits\Plugins\HasTimeout;

class MediaBrowserConnector extends Connector
{
    use AcceptsJson;
    use AlwaysThrowOnErrors;
    use HasTimeout;

    protected int $connectTimeout = 5;

    protected int $requestTimeout = 15;

    public function __construct(
        protected readonly string $url,
        #[\SensitiveParameter] protected readonly string $apiKey,
    ) {}

    public function resolveBaseUrl(): string
    {
        return $this->url;
    }

    protected function defaultAuth(): HeaderAuthenticator
    {
        return new HeaderAuthenticator("MediaBrowser Token=\"{$this->apiKey}\"", 'Authorization'); // Jellyfin and Emby both accept this header; Jellyfin is dropping Emby's X-Emby-Token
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

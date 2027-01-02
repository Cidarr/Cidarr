<?php

namespace App\Support;

use App\Data\PlexPin;
use App\Data\PlexServerAddress;
use App\Exceptions\ServiceConnectionFailed;
use App\Http\Integrations\PlexTv\PlexTvConnector;
use App\Http\Integrations\PlexTv\Requests\CreatePin;
use App\Http\Integrations\PlexTv\Requests\GetPin;
use App\Http\Integrations\PlexTv\Requests\GetResources;
use App\Http\Integrations\PlexTv\Requests\Ping;
use App\Models\Setting;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Exceptions\Request\Statuses\NotFoundException;
use Saloon\Exceptions\SaloonException;
use Saloon\Http\Request;
use Saloon\Http\Response;

final readonly class PlexAccount
{
    private const string CLIENT_IDENTIFIER = 'plex_client_identifier';

    private const string PRODUCT = 'Cidarr';

    public function __construct(private PlexTvConnector $plexTv = new PlexTvConnector) {}

    /**
     * @return array<string, string>
     */
    public static function clientHeaders(): array
    {
        return [
            'X-Plex-Client-Identifier' => self::clientIdentifier(),
            'X-Plex-Product' => self::PRODUCT,
            'X-Plex-Device-Name' => self::PRODUCT,
            'X-Plex-Version' => config()->string('cidarr.version'),
        ];
    }

    public function createPin(): PlexPin
    {
        $request = new CreatePin;

        return $request->createDtoFromResponse($this->send($request));
    }

    public function signInUrl(PlexPin $pin): string
    {
        return 'https://app.plex.tv/auth#?'.Arr::query([
            'clientID' => self::clientIdentifier(),
            'code' => $pin->code,
            'context' => ['device' => ['product' => self::PRODUCT]],
        ]);
    }

    public function tokenFor(int $pinId): ?string
    {
        $request = new GetPin($pinId);

        return $request->createDtoFromResponse($this->send($request))->token;
    }

    /**
     * @return Collection<int, PlexServerAddress>
     */
    public function servers(#[\SensitiveParameter] string $token): Collection
    {
        $request = new GetResources($token);

        return $request->createDtoFromResponse($this->send($request));
    }

    public function keepTokenAlive(#[\SensitiveParameter] string $token): void
    {
        try {
            $this->plexTv->send(new Ping($token)); // plex.tv expires tokens that are not used for a long time
        } catch (SaloonException $exception) {
            Log::debug("Could not ping plex.tv: {$exception->getMessage()}");
        }
    }

    private static function clientIdentifier(): string
    {
        return (string) Setting::query()->firstOrCreate(['key' => self::CLIENT_IDENTIFIER], ['value' => Str::uuid()->toString()])->value;
    }

    private function send(Request $request): Response
    {
        try {
            $response = $this->plexTv->send($request);
            $response->array();

            return $response;
        } catch (FatalRequestException $exception) {
            throw new ServiceConnectionFailed("Can't reach plex.tv: ".ConnectionError::reason($exception), previous: $exception);
        } catch (NotFoundException $exception) {
            throw new ServiceConnectionFailed('The sign-in expired. Sign in with Plex again.', previous: $exception);
        } catch (RequestException $exception) {
            throw new ServiceConnectionFailed("plex.tv answered with HTTP {$exception->getStatus()}. Try again later.", previous: $exception);
        } catch (JsonException $exception) {
            throw new ServiceConnectionFailed('plex.tv gave an answer that Cidarr does not understand. Try again later.', previous: $exception);
        }
    }
}

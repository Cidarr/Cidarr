<?php

use App\Actions\TestArrConnection;
use App\Enums\ArrType;
use App\Exceptions\ArrConnectionFailed;
use App\Http\Integrations\Arr\Requests\GetApiInfo;
use App\Http\Integrations\Arr\Requests\GetRootFolders;
use App\Http\Integrations\Arr\Requests\GetSystemStatus;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;

/**
 * @param  array<string, mixed>  $status
 */
function fakeArr(string $apiVersion = 'v3', array $status = ['appName' => 'Sonarr', 'instanceName' => 'Sonarr', 'version' => '4.0.20.3014']): void
{
    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => $apiVersion, 'deprecated' => []]),
        GetSystemStatus::class => MockResponse::make($status),
        GetRootFolders::class => MockResponse::make([['path' => '/tv', 'accessible' => true, 'freeSpace' => 1000]]),
    ]);
}

test('reads the version, status and root folders of a real arr', function (ArrType $type, string $url, string $apiKey, string $appName, string $rootFolder) {
    Saloon::fake([
        GetApiInfo::class => MockResponse::fixture("arr/{$type->value}/api"),
        GetSystemStatus::class => MockResponse::fixture("arr/{$type->value}/system-status"),
        GetRootFolders::class => MockResponse::fixture("arr/{$type->value}/rootfolder"),
    ]);

    $check = app(TestArrConnection::class)->handle($type, $url, $apiKey);

    expect($check->apiVersion)->toBe('v3')
        ->and($check->status->appName)->toBe($appName)
        ->and($check->rootFolders->pluck('path')->all())->toBe([$rootFolder])
        ->and($check->rootFolders->first()?->accessible)->toBeTrue();
})->with([
    'Sonarr v4' => [ArrType::Sonarr, 'http://sonarr-dev:8989', '00000000000000000000000000500a77', 'Sonarr', '/sandbox/media/tv'],
    'Radarr v7' => [ArrType::Radarr, 'http://radarr-dev:7878', '00000000000000000000000000a0aa77', 'Radarr', '/sandbox/media/movies'],
]);

test('uses the newest API version the arr offers', function () {
    Saloon::fake([
        'http://sonarr:8989/api' => MockResponse::make(['current' => 'v5', 'deprecated' => []]),
        'http://sonarr:8989/api/v5/system/status' => MockResponse::make(['appName' => 'Sonarr', 'instanceName' => 'Sonarr', 'version' => '5.0.0']),
        'http://sonarr:8989/api/v5/rootfolder' => MockResponse::make([['path' => '/tv', 'accessible' => true, 'freeSpace' => 1000]]),
    ]);

    $check = app(TestArrConnection::class)->handle(ArrType::Sonarr, 'http://sonarr:8989/', 'key');

    expect($check->apiVersion)->toBe('v5')
        ->and($check->status->version)->toBe('5.0.0');
});

test('explains why a connection fails', function (Closure $fake, string $message) {
    $fake();

    expect(fn () => app(TestArrConnection::class)->handle(ArrType::Sonarr, 'http://sonarr:8989', 'key'))
        ->toThrow(ArrConnectionFailed::class, $message);
})->with([
    'unreachable' => [fn () => Saloon::fake([GetApiInfo::class => MockResponse::make()->throw(fn (PendingRequest $request) => new FatalRequestException(new ConnectException('cURL error 7: Failed to connect to sonarr port 8989 after 1 ms: Connection refused (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)', new PsrRequest('GET', 'http://sonarr:8989/api')), $request))]), "Can't reach http://sonarr:8989: Failed to connect to sonarr port 8989 after 1 ms: Connection refused."],
    'wrong API key' => [fn () => Saloon::fake([GetApiInfo::class => MockResponse::make(status: 401)]), 'Sonarr rejected the API key.'],
    'wrong address' => [fn () => Saloon::fake([GetApiInfo::class => MockResponse::make(status: 404)]), 'No Sonarr answered at http://sonarr:8989.'],
    'server error' => [fn () => Saloon::fake([GetApiInfo::class => MockResponse::make(status: 500)]), 'http://sonarr:8989 answered with HTTP 500.'],
    'a web page instead of the API' => [fn () => Saloon::fake([GetApiInfo::class => MockResponse::make('<html>login</html>')]), 'answered, but not like Sonarr does.'],
    'too old' => [fn () => fakeArr(apiVersion: 'v2'), 'Sonarr offers API version "v2", but Cidarr needs v3 or newer.'],
    'a Radarr set up as Sonarr' => [fn () => fakeArr(status: ['appName' => 'Radarr', 'version' => '7.0.3']), 'That address belongs to Radarr, not Sonarr.'],
]);

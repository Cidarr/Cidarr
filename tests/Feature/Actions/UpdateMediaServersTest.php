<?php

use App\Actions\CheckMediaServers;
use App\Actions\UpdateMediaServers;
use App\Enums\ServiceConnectionType;
use App\Http\Integrations\MediaBrowser\Requests\GetItems;
use App\Http\Integrations\MediaBrowser\Requests\GetVirtualFolders;
use App\Http\Integrations\MediaBrowser\Requests\RefreshItem;
use App\Http\Integrations\MediaBrowser\Requests\ReportUpdatedMedia;
use App\Http\Integrations\Plex\Requests\GetSections;
use App\Http\Integrations\Plex\Requests\RefreshSection;
use App\Http\Integrations\PlexTv\Requests\Ping;
use App\Models\ServiceConnection;
use Illuminate\Support\Str;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Saloon\Laravel\Facades\Saloon;

/**
 * @param  array<string, string>  $settings
 */
function mediaServerConnection(ServiceConnectionType $type, array $settings = []): ServiceConnection
{
    return ServiceConnection::factory()->mediaServer($type, $settings)->create();
}

function fakeJellyfinLibraries(string ...$folders): void
{
    Saloon::fake([
        GetVirtualFolders::class => MockResponse::make([['Name' => 'Media', 'Locations' => $folders, 'ItemId' => 'f137a2dd']]),
        ReportUpdatedMedia::class => MockResponse::make(status: 204),
    ]);
}

test('tells Jellyfin and Emby which file is gone and which one is new, at the path the server uses', function (ServiceConnectionType $type) {
    mediaServerConnection($type, ['url' => 'http://server:8096/', 'api_key' => 'secret-key', 'map_from' => '/media/', 'map_to' => '/data/media']);
    fakeJellyfinLibraries('/data/media/movies');

    app(UpdateMediaServers::class)->handle('/media/movies/Sintel (2010)/Sintel.mp4', '/media/movies/Sintel (2010)/Sintel.mkv');

    Saloon::assertSent(fn (Request $request, Response $response): bool => $response->getPendingRequest()->getUrl() === 'http://server:8096/Library/Media/Updated'
        && $response->getPendingRequest()->headers()->get('Authorization') === 'MediaBrowser Token="secret-key"'
        && $response->getPendingRequest()->body()?->all() === ['Updates' => [
            ['Path' => '/data/media/movies/Sintel (2010)/Sintel.mkv', 'UpdateType' => 'Deleted'],
            ['Path' => '/data/media/movies/Sintel (2010)/Sintel.mp4', 'UpdateType' => 'Created'],
        ]]);
    Saloon::assertNotSent(RefreshItem::class);
})->with([
    'Jellyfin' => [ServiceConnectionType::Jellyfin],
    'Emby' => [ServiceConnectionType::Emby],
]);

test('makes Jellyfin and Emby read a file again when it kept its name, because they skip it when the date is the same', function (string $path, string $expectedItemId, string $separator = '/') {
    $folder = $separator === '/' ? '/data' : 'D:\\data';
    mediaServerConnection(ServiceConnectionType::Jellyfin, ['map_from' => '/media', 'map_to' => $separator === '/' ? '/data' : 'D:/data']);
    Saloon::fake([
        GetVirtualFolders::class => MockResponse::make([['Locations' => [$folder], 'ItemId' => 'library']]),
        ReportUpdatedMedia::class => MockResponse::make(status: 204),
        GetItems::class => fn (PendingRequest $request): MockResponse => MockResponse::make(['Items' => collect(match ($request->query()->all()) {
            ['ParentId' => 'library', 'Recursive' => 'false', 'Fields' => 'Path'] => [
                ['Id' => 'collection'],
                ['Id' => 'movie', 'Path' => '/data/Sintel (2010)/Sintel.mp4'],
                ['Id' => 'other-series', 'Path' => '/data/Pioneer'],
                ['Id' => 'series', 'Path' => '/data/Pioneer One'],
            ],
            ['ParentId' => 'series', 'Recursive' => 'true', 'Fields' => 'Path'] => [
                ['Id' => 'season', 'Path' => '/data/Pioneer One/Season 1'],
                ['Id' => 'episode-1', 'Path' => '/data/Pioneer One/Season 1/S01E01.mp4'],
                ['Id' => 'episode-2', 'Path' => '/data/Pioneer One/Season 1/S01E02.mp4'],
            ],
        })->map(fn (array $item): array => isset($item['Path']) ? [...$item, 'Path' => Str::of($item['Path'])->replace('/data', $folder)->replace('/', $separator)->toString()] : $item)->all()]),
        RefreshItem::class => MockResponse::make(status: 204),
    ]);

    app(UpdateMediaServers::class)->handle($path, $path);

    Saloon::assertSent(fn (Request $request): bool => $request->resolveEndpoint() === "/Items/{$expectedItemId}/Refresh");
    Saloon::assertSent(ReportUpdatedMedia::class);
})->with([
    'movie' => ['/media/Sintel (2010)/Sintel.mp4', 'movie'],
    'episode' => ['/media/Pioneer One/Season 1/S01E02.mp4', 'episode-2'],
    'episode on Windows, mapped with forward slashes' => ['/media/Pioneer One/Season 1/S01E02.mp4', 'episode-2', '\\'],
]);

test('scans only the folder of the file in Plex, in the library that holds it', function (string $mapFrom, string $mapTo, string $location, string $expectedFolder) {
    mediaServerConnection(ServiceConnectionType::Plex, ['map_from' => $mapFrom, 'map_to' => $mapTo]);
    Saloon::fake([
        GetSections::class => MockResponse::make(['MediaContainer' => ['Directory' => [
            ['key' => '1', 'type' => 'movie', 'Location' => [['id' => 1, 'path' => '/other/movies']]],
            ['key' => '2', 'type' => 'movie', 'Location' => [['id' => 2, 'path' => $location]]],
        ]]]),
        RefreshSection::class => MockResponse::make(),
    ]);

    app(UpdateMediaServers::class)->handle('/media/movies/Sintel (2010)/Sintel.mp4');

    Saloon::assertSentCount(2);
    Saloon::assertSent(fn (Request $request, Response $response): bool => $request->resolveEndpoint() === '/library/sections/2/refresh'
        && $response->getPendingRequest()->query()->all() === ['path' => $expectedFolder]);
})->with([
    'same paths' => ['', '', '/media/movies', '/media/movies/Sintel (2010)'],
    'mapped paths' => ['/media', '/data', '/data/movies', '/data/movies/Sintel (2010)'],
    'file right in the mapped folder' => ['/media/movies/Sintel (2010)', '/', '/', '/'],
    'Plex on Windows' => ['/media', 'D:\\Media', 'D:\\Media\\movies', 'D:\\Media\\movies\\Sintel (2010)'],
]);

test('leaves servers alone that are disabled or have no library with the file', function () {
    mediaServerConnection(ServiceConnectionType::Jellyfin)->update(['enabled' => false]);
    $emby = mediaServerConnection(ServiceConnectionType::Emby);
    fakeJellyfinLibraries('/movies-4k');

    app(UpdateMediaServers::class)->handle('/movies/Sintel.mp4');

    Saloon::assertSentCount(1);
    Saloon::assertNotSent(ReportUpdatedMedia::class);
    expect($emby->fresh()?->error)->toBeNull();
});

test('remembers why an update failed until the server works again, and still updates the other servers', function () {
    $plex = mediaServerConnection(ServiceConnectionType::Plex);
    mediaServerConnection(ServiceConnectionType::Jellyfin);
    Saloon::fake([
        GetSections::class => MockResponse::make('<html><h1>401 Unauthorized</h1></html>', 401),
        GetVirtualFolders::class => MockResponse::make([['Locations' => ['/movies']]]),
        GetItems::class => MockResponse::make(['Items' => []]),
        ReportUpdatedMedia::class => MockResponse::make(status: 204),
    ]);

    app(UpdateMediaServers::class)->handle('/movies/Sintel.mp4');

    Saloon::assertSent(ReportUpdatedMedia::class);
    expect($plex->fresh()?->error)->toBe('Plex no longer accepts this sign-in. Sign in with Plex again.');

    Saloon::fake([
        GetSections::class => MockResponse::make(['MediaContainer' => ['Directory' => []]]),
        GetVirtualFolders::class => MockResponse::make([]),
        Ping::class => MockResponse::make(['pong' => true]),
    ]);

    app(CheckMediaServers::class)->handle();

    expect($plex->fresh()?->error)->toBeNull();
});

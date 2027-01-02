<?php

use App\Http\Integrations\MediaBrowser\Requests\GetVirtualFolders;
use App\Http\Integrations\Plex\Requests\GetSections;
use App\Http\Integrations\PlexTv\Requests\CreatePin;
use App\Http\Integrations\PlexTv\Requests\GetPin;
use App\Http\Integrations\PlexTv\Requests\GetResources;
use App\Models\ArrConnection;
use App\Models\Movie;
use App\Models\ServiceConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * @param  array<string, string>  $settings
 * @return array<string, mixed>
 */
function jellyfinPayload(array $settings = []): array
{
    return [
        'type' => 'jellyfin',
        'name' => 'Living room',
        'enabled' => true,
        'settings' => ['url' => 'http://jellyfin:8096', 'api_key' => 'top-secret', 'map_from' => '', 'map_to' => '', ...$settings],
    ];
}

function fakeJellyfin(string ...$libraryFolders): void
{
    Saloon::fake([GetVirtualFolders::class => MockResponse::make([['Locations' => $libraryFolders]])]);
}

test('adds a media server, and never sends its key to the browser', function () {
    fakeJellyfin('/movies');

    $this->post(route('settings.connect.store'), jellyfinPayload())
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.message', 'Connection added.')
        ->assertInertiaFlashMissing('firstSync');

    expect(ServiceConnection::query()->sole()->mediaServerSettings()->apiKey)->toBe('top-secret')
        ->and(DB::table('service_connections')->value('settings'))->not->toContain('top-secret');

    $this->get(route('settings.connect.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('connections.0.type_label', 'Jellyfin')
            ->where('connections.0.settings', ['url' => 'http://jellyfin:8096', 'map_from' => '', 'map_to' => ''])
            ->where('uploads', null),
        )
        ->assertDontSee('top-secret');
});

test('keeps the key when a media server is saved without a new one, and clears its last error', function () {
    fakeJellyfin('/movies');
    $connection = ServiceConnection::factory()->mediaServer(settings: ['api_key' => 'top-secret'])->create(['error' => 'Jellyfin rejected the API key.']);

    $this->put(route('settings.connect.update', $connection), jellyfinPayload(['api_key' => '']))->assertSessionHasNoErrors();

    expect($connection->refresh()->mediaServerSettings()->apiKey)->toBe('top-secret')
        ->and($connection->name)->toBe('Living room')
        ->and($connection->error)->toBeNull();
});

test('does not add a media server that rejects the key', function () {
    Saloon::fake([GetVirtualFolders::class => MockResponse::make(status: 401)]);

    $this->post(route('settings.connect.store'), jellyfinPayload())
        ->assertSessionHasErrors(['connection' => "Jellyfin rejected the API key. Create one in Jellyfin's settings under API Keys."]);

    $this->assertDatabaseEmpty('service_connections');
});

test('says so when the address belongs to another program', function (string $type, string $request, array $answer, string $message) {
    Saloon::fake([$request => MockResponse::make($answer)]);

    $this->postJson(route('settings.connect.test'), [...jellyfinPayload(), 'type' => $type])
        ->assertExactJson(['successful' => false, 'message' => $message]);
})->with([
    'Jellyfin' => ['jellyfin', GetVirtualFolders::class, ['status' => 'ok'], 'http://jellyfin:8096 answered, but not like Jellyfin does. Check the address.'],
    'Plex' => ['plex', GetSections::class, ['status' => 'ok'], 'http://jellyfin:8096 answered, but not like Plex does. Check the address.'],
]);

test('warns when the server has no libraries, also before Radarr and Sonarr are synced', function () {
    Saloon::fake([GetVirtualFolders::class => MockResponse::make([])]);

    $this->post(route('settings.connect.store'), jellyfinPayload())
        ->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'Connection added, but Jellyfin has no libraries yet. Add your media folders in Jellyfin first.']);
});

test('has no storage to sync for a media server', function () {
    $connection = ServiceConnection::factory()->mediaServer()->create();

    $this->getJson(route('settings.connect.sync.show', $connection))->assertNotFound();
    $this->post(route('settings.connect.sync.store', $connection), ['scope' => 'all', 'delete_removed' => false])->assertNotFound();
});

test('asks for Map Paths when the server has no library at the path Cidarr uses', function (array $settings, bool $hasWarning, string $message) {
    fakeJellyfin('/data/media/movies');
    $radarr = ArrConnection::factory()->create();
    $radarr->pathMappings()->create(['remote_path' => '/movies', 'local_path' => '/media/movies']);
    Movie::factory()->create(['arr_connection_id' => $radarr->id, 'root_folder_path' => '/movies']);

    $this->postJson(route('settings.connect.test'), jellyfinPayload($settings))
        ->assertExactJson(['successful' => true, 'hasWarning' => $hasWarning, 'message' => $message]);
})->with([
    'without a mapping' => [[], true, 'Connected, but Jellyfin has no library for /media/movies. Its library folders are /data/media/movies. Use Map Paths if these are the same files.'],
    'with a mapping' => [['map_from' => '/media', 'map_to' => '/data/media'], false, 'Connected to Jellyfin.'],
]);

test('rejects settings that cannot work', function (array $payload, string $field, string $message) {
    Saloon::fake([]);

    $this->post(route('settings.connect.store'), array_replace_recursive(jellyfinPayload(), $payload))
        ->assertSessionHasErrors(["settings.{$field}" => $message]);
})->with([
    'no API key' => [['settings' => ['api_key' => '']], 'api_key', 'Enter the API key.'],
    'not signed in with Plex' => [['type' => 'plex', 'settings' => ['api_key' => '']], 'api_key', 'Sign in with Plex first.'],
    'half a path mapping' => [['settings' => ['map_from' => '/media']], 'map_to', 'Fill in both Map Paths fields, or leave both empty.'],
]);

test('signs in with Plex and offers the local addresses of your own servers first', function () {
    Saloon::fake([
        CreatePin::class => MockResponse::make(['id' => 42, 'code' => 'abc123'], 201),
        GetPin::class => MockResponse::make(['id' => 42, 'authToken' => null]),
    ]);

    $signIn = $this->postJson(route('settings.connect.plex.sign-in.store'))->assertJson(['error' => null, 'pinId' => 42]);

    expect($signIn->json('url'))->toStartWith('https://app.plex.tv/auth#?clientID=')->toContain('code=abc123');

    $this->getJson(route('settings.connect.plex.sign-in.show', 42))->assertExactJson(['error' => null, 'token' => null, 'servers' => []]);

    Saloon::fake([
        GetPin::class => MockResponse::make(['id' => 42, 'authToken' => 'plex-token']),
        GetResources::class => MockResponse::make([
            ['name' => 'Phone', 'provides' => 'client', 'owned' => true, 'connections' => []],
            ['name' => 'Server of a friend', 'provides' => 'server', 'owned' => false, 'connections' => [['address' => '10.0.0.9', 'port' => 32400, 'local' => true, 'relay' => false]]],
            ['name' => 'Home', 'provides' => 'server', 'owned' => true, 'connections' => [
                ['protocol' => 'https', 'address' => '203.0.113.5', 'port' => 32400, 'uri' => 'https://203-0-113-5.abc.plex.direct:32400', 'local' => false, 'relay' => false],
                ['protocol' => 'https', 'address' => '192.168.1.5', 'port' => 32400, 'uri' => 'https://192-168-1-5.abc.plex.direct:32400', 'local' => true, 'relay' => false],
                ['protocol' => 'https', 'address' => 'fd00::5', 'port' => 32400, 'uri' => 'https://fd00--5.abc.plex.direct:32400', 'local' => true, 'relay' => false],
                ['protocol' => 'https', 'address' => '198.51.100.7', 'port' => 8443, 'uri' => 'https://198-51-100-7.abc.plex.direct:8443', 'local' => false, 'relay' => true],
            ]],
        ]),
    ]);

    $this->getJson(route('settings.connect.plex.sign-in.show', 42))->assertExactJson([
        'error' => null,
        'token' => 'plex-token',
        'servers' => [
            ['label' => 'Home (192.168.1.5)', 'url' => 'http://192.168.1.5:32400'],
            ['label' => 'Home (fd00::5)', 'url' => 'http://[fd00::5]:32400'],
            ['label' => 'Home (203.0.113.5, remote)', 'url' => 'https://203-0-113-5.abc.plex.direct:32400'],
        ],
    ]);
});

test('explains that the Plex sign-in expired', function () {
    Saloon::fake([GetPin::class => MockResponse::make(['errors' => [['code' => 1020]]], 404)]);

    $this->getJson(route('settings.connect.plex.sign-in.show', 42))->assertJson(['error' => 'The sign-in expired. Sign in with Plex again.']);
});

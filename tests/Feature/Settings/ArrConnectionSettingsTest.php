<?php

use App\Actions\EnsureApiKey;
use App\Enums\ArrType;
use App\Http\Integrations\Arr\Requests\AddNotification;
use App\Http\Integrations\Arr\Requests\GetApiInfo;
use App\Http\Integrations\Arr\Requests\GetNotifications;
use App\Http\Integrations\Arr\Requests\GetRootFolders;
use App\Http\Integrations\Arr\Requests\GetSystemStatus;
use App\Http\Integrations\Arr\Requests\UpdateNotification;
use App\Jobs\SyncArrLibraryJob;
use App\Models\ArrConnection;
use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    Queue::fake([SyncArrLibraryJob::class]);
});

function fakeWorkingRadarr(string $apiVersion = 'v3', ?string $expectedApiKey = null): void
{
    $authorize = static fn (PendingRequest $request, MockResponse $ok): MockResponse => $expectedApiKey === null || $request->headers()->get('X-Api-Key') === $expectedApiKey
        ? $ok
        : MockResponse::make(status: 401);

    Saloon::fake([
        GetApiInfo::class => fn (PendingRequest $request): MockResponse => $authorize($request, MockResponse::make(['current' => $apiVersion])),
        GetSystemStatus::class => fn (PendingRequest $request): MockResponse => $authorize($request, MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr 4K', 'version' => '7.0.3.10918'])),
        GetRootFolders::class => fn (PendingRequest $request): MockResponse => $authorize($request, MockResponse::make([['path' => '/movies', 'accessible' => true, 'freeSpace' => 1000]])),
    ]);
}

test('lists the connections of one arr type without their API keys, with their webhook info', function () {
    Saloon::fake([]);
    $radarr = ArrConnection::factory()->create(['name' => 'Radarr 4K', 'url' => 'http://radarr:7878', 'api_key' => 'radarr-secret']);
    ArrConnection::factory()->sonarr()->create(['name' => 'Sonarr']);
    $cidarrApiKey = app(EnsureApiKey::class)->handle();

    $this->get(route('settings.arr.index', 'radarr'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/ArrConnections')
            ->where('type', 'radarr')
            ->where('defaultCidarrUrl', 'http://cidarr:5656')
            ->has('connections', 1)
            ->where('connections.0.name', 'Radarr 4K')
            ->where('connections.0.cidarrUrl', 'http://cidarr:5656')
            ->where('connections.0.webhookPath', "/api/v1/webhook/{$radarr->id}?apikey={$cidarrApiKey}")
            ->missing('connections.0.api_key')
            ->missing('webhookStatuses'),
        )
        ->assertDontSee('radarr-secret');
});

test('checks live webhook status for enabled connections via deferred props', function () {
    $apiKey = app(EnsureApiKey::class)->handle();
    $configured = ArrConnection::factory()->create(['name' => 'Configured', 'url' => 'http://radarr-ok:7878', 'cidarr_url' => 'http://cidarr:5656']);
    $missing = ArrConnection::factory()->create(['name' => 'Missing', 'url' => 'http://radarr-missing:7878']);
    $staleKey = ArrConnection::factory()->create(['name' => 'Stale Key', 'url' => 'http://radarr-stale:7878']);
    $missingTrigger = ArrConnection::factory()->create(['name' => 'Missing Trigger', 'url' => 'http://radarr-trigger:7878']);
    $unauthorized = ArrConnection::factory()->create(['name' => 'Bad Key', 'url' => 'http://radarr-badkey:7878']);
    $unreachable = ArrConnection::factory()->create(['name' => 'Down', 'url' => 'http://radarr-down:7878']);
    $disabled = ArrConnection::factory()->create(['name' => 'Disabled', 'url' => 'http://radarr-disabled:7878', 'enabled' => false]);

    $validWebhook = fn (int $connectionId, string $key, bool $onRename = true): array => [[
        'id' => 1,
        'name' => 'Manual cidarr',
        'implementation' => 'Webhook',
        'onDownload' => true,
        'onUpgrade' => true,
        'onRename' => $onRename,
        'onMovieAdded' => true,
        'onMovieDelete' => true,
        'onMovieFileDelete' => true,
        'onMovieFileDeleteForUpgrade' => true,
        'fields' => [
            ['name' => 'url', 'value' => "http://cidarr:5656/api/v1/webhook/{$connectionId}?apikey={$key}"],
            ['name' => 'method', 'value' => 1],
        ],
    ]];

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(status: 503),
        GetNotifications::class => fn ($pendingRequest): MockResponse => match (true) {
            str_contains($pendingRequest->getUrl(), 'radarr-ok') => MockResponse::make($validWebhook($configured->id, $apiKey)),
            str_contains($pendingRequest->getUrl(), 'radarr-missing') => MockResponse::make([]),
            str_contains($pendingRequest->getUrl(), 'radarr-stale') => MockResponse::make($validWebhook($staleKey->id, 'old-key')),
            str_contains($pendingRequest->getUrl(), 'radarr-trigger') => MockResponse::make($validWebhook($missingTrigger->id, $apiKey, onRename: false)),
            str_contains($pendingRequest->getUrl(), 'radarr-badkey') => MockResponse::make(status: 401),
            default => MockResponse::make(status: 500),
        },
    ]);

    $this->get(route('settings.arr.index', 'radarr'))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where("webhookStatuses.{$configured->id}.state", 'configured')
                ->where("webhookStatuses.{$missing->id}.state", 'missing')
                ->where("webhookStatuses.{$staleKey->id}.state", 'outdated')
                ->where("webhookStatuses.{$staleKey->id}.reason", 'The webhook API key is out of date.')
                ->where("webhookStatuses.{$missingTrigger->id}.state", 'outdated')
                ->where("webhookStatuses.{$missingTrigger->id}.reason", 'Missing required triggers: On Rename.')
                ->where("webhookStatuses.{$unauthorized->id}.state", 'unauthorized')
                ->where("webhookStatuses.{$unreachable->id}.state", 'unreachable')
                ->missing("webhookStatuses.{$disabled->id}"),
            ),
        );
});

test('uses the stored cidarr URL when set, otherwise falls back to the current host', function () {
    ArrConnection::factory()->create(['name' => 'Radarr 1', 'url' => 'http://radarr:7878', 'cidarr_url' => 'https://cidarr.lan']);
    ArrConnection::factory()->create(['name' => 'Radarr 2', 'url' => 'http://radarr2:7878']);

    $this->get('http://192.168.1.10:5656/settings/radarr')
        ->assertInertia(fn (Assert $page) => $page
            ->where('defaultCidarrUrl', 'http://192.168.1.10:5656')
            ->where('connections.0.cidarrUrl', 'https://cidarr.lan')
            ->where('connections.1.cidarrUrl', 'http://192.168.1.10:5656'),
        );
});

test('adds a connection after testing it, and stores the API key encrypted', function () {
    fakeWorkingRadarr();

    $this->from(route('settings.arr.index', 'radarr'))
        ->post(route('settings.arr.store', 'radarr'), ['name' => 'Radarr 4K', 'url' => 'http://radarr:7878', 'api_key' => 'radarr-secret', 'enabled' => true, 'setup_webhook' => false])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.arr.index', 'radarr'))
        ->assertInertiaFlash('toast.message', 'Radarr connection added and library sync started.');

    $connection = ArrConnection::query()->sole();
    expect($connection->type)->toBe(ArrType::Radarr)
        ->and($connection->api_key)->toBe('radarr-secret')
        ->and($connection->api_version)->toBe('v3')
        ->and(DB::table('arr_connections')->value('api_key'))->not->toContain('radarr-secret');
});

test('adds a connection and sets up its webhook automatically when requested', function () {
    $webhookCreated = false;

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr 4K', 'version' => '7.0.3.10918']),
        GetRootFolders::class => MockResponse::make([['path' => '/movies', 'accessible' => true, 'freeSpace' => 1000]]),
        GetNotifications::class => MockResponse::make([]),
        AddNotification::class => function () use (&$webhookCreated): MockResponse {
            $webhookCreated = true;

            return MockResponse::make(['id' => 14, 'name' => 'cidarr', 'implementation' => 'Webhook'], 201);
        },
    ]);

    $this->from(route('settings.arr.index', 'radarr'))
        ->post(route('settings.arr.store', 'radarr'), [
            'name' => 'Radarr 4K',
            'url' => 'http://radarr:7878',
            'cidarr_url' => 'http://cidarr:5656/',
            'api_key' => 'radarr-secret',
            'enabled' => true,
            'setup_webhook' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.arr.index', 'radarr'))
        ->assertInertiaFlash('toast.type', 'success')
        ->assertInertiaFlash('toast.message', 'Radarr connection added, webhook set up, and library sync started.');

    expect(ArrConnection::query()->sole()->cidarr_url)->toBe('http://cidarr:5656')
        ->and($webhookCreated)->toBeTrue();
});

test('keeps the added connection and flashes a warning when automatic webhook setup fails', function () {
    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr 4K', 'version' => '7.0.3.10918']),
        GetRootFolders::class => MockResponse::make([['path' => '/movies', 'accessible' => true, 'freeSpace' => 1000]]),
        GetNotifications::class => MockResponse::make([]),
        AddNotification::class => MockResponse::make([
            ['propertyName' => 'Url', 'errorMessage' => 'Unable to send test message: Connection refused'],
        ], 400),
    ]);

    $this->from(route('settings.arr.index', 'radarr'))
        ->post(route('settings.arr.store', 'radarr'), [
            'name' => 'Radarr 4K',
            'url' => 'http://radarr:7878',
            'cidarr_url' => 'http://localhost:5656',
            'api_key' => 'radarr-secret',
            'enabled' => true,
            'setup_webhook' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.arr.index', 'radarr'))
        ->assertInertiaFlash('toast.type', 'warning');

    expect(ArrConnection::query()->sole()->name)->toBe('Radarr 4K');
});

test('does not add a connection that fails its test', function () {
    Saloon::fake([GetApiInfo::class => MockResponse::make(status: 401)]);

    $this->post(route('settings.arr.store', 'radarr'), ['name' => 'Radarr', 'url' => 'http://radarr:7878', 'api_key' => 'wrong', 'enabled' => true])
        ->assertSessionHasErrors(['connection' => 'Radarr rejected the API key. Copy it from Radarr\'s Settings → General → Security.']);

    expect(ArrConnection::query()->count())->toBe(0);
});

test('saves a disabled connection without testing it', function () {
    Saloon::fake([]);

    $this->post(route('settings.arr.store', 'radarr'), ['name' => 'Radarr', 'url' => 'http://radarr:7878', 'api_key' => 'key', 'enabled' => false])
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.message', 'Radarr connection added.');

    expect(ArrConnection::query()->sole()->enabled)->toBeFalse();
});

test('keeps and authenticates with the stored API key when the field is left empty', function () {
    fakeWorkingRadarr(apiVersion: 'v5', expectedApiKey: 'stored-secret');
    $connection = ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_key' => 'stored-secret', 'api_version' => 'v3']);

    $this->put(route('settings.arr.update', ['radarr', $connection]), ['name' => 'Renamed', 'url' => 'http://radarr:7878', 'cidarr_url' => 'https://cidarr.lan/', 'api_key' => '', 'enabled' => true])
        ->assertSessionHasNoErrors();

    $connection->refresh();
    expect($connection->name)->toBe('Renamed')
        ->and($connection->cidarr_url)->toBe('https://cidarr.lan')
        ->and($connection->api_key)->toBe('stored-secret')
        ->and($connection->api_version)->toBe('v5');
});

test('does not touch a connection through the page of the other arr', function (string $method, string $route, array $payload) {
    $connection = ArrConnection::factory()->create(['name' => 'Radarr']);

    $this->{$method}(route($route, ['sonarr', $connection]), $payload)
        ->assertNotFound();

    expect($connection->fresh()?->name)->toBe('Radarr');
})->with([
    'edit' => ['put', 'settings.arr.update', ['name' => 'Renamed', 'url' => 'http://radarr:7878', 'enabled' => false]],
    'delete' => ['delete', 'settings.arr.destroy', []],
    'webhook' => ['postJson', 'settings.arr.webhook', ['cidarr_url' => 'http://cidarr:5656']],
]);

test('the test button reports what it found and uses the stored key when omitted', function () {
    fakeWorkingRadarr(expectedApiKey: 'stored-secret');
    $connection = ArrConnection::factory()->create(['api_key' => 'stored-secret']);

    $this->postJson(route('settings.arr.test', 'radarr'), ['url' => 'http://radarr:7878', 'connection_id' => $connection->id])
        ->assertOk()
        ->assertJson([
            'successful' => true,
            'message' => 'Connected to Radarr 7.0.3.10918 (API v3).',
            'instanceName' => 'Radarr 4K',
            'rootFolders' => [['path' => '/movies', 'accessible' => true]],
        ]);
});

test('the test button explains a failure', function () {
    Saloon::fake([GetApiInfo::class => MockResponse::make(status: 404)]);

    $this->postJson(route('settings.arr.test', 'radarr'), ['url' => 'http://radarr:7878', 'api_key' => 'key'])
        ->assertOk()
        ->assertJson(['successful' => false, 'message' => 'No Radarr answered at http://radarr:7878. Check the address, and include the URL base (such as /radarr) if Radarr uses one.']);
});

test('creates the cidarr webhook in Radarr via its notification API', function () {
    $connection = ArrConnection::factory()->create(['name' => 'Radarr 4K', 'url' => 'http://radarr:7878', 'api_version' => 'v3']);
    $apiKey = app(EnsureApiKey::class)->handle();
    $expectedUrl = "http://cidarr:5656/api/v1/webhook/{$connection->id}?apikey={$apiKey}";

    Saloon::fake([
        'http://radarr:7878/api/v3/notification' => function (PendingRequest $request) use ($expectedUrl): MockResponse {
            if ($request->getMethod()->value === 'GET') {
                return MockResponse::make([]);
            }

            $body = $request->body()?->all() ?? [];
            $valid = ($body['onDownload'] ?? false) === true
                && ($body['onUpgrade'] ?? false) === true
                && ($body['onRename'] ?? false) === true
                && ($body['onMovieAdded'] ?? false) === true
                && ($body['onMovieDelete'] ?? false) === true
                && ($body['onMovieFileDelete'] ?? false) === true
                && ($body['onMovieFileDeleteForUpgrade'] ?? false) === true
                && ($body['fields'] ?? null) === [
                    ['name' => 'url', 'value' => $expectedUrl],
                    ['name' => 'method', 'value' => 1],
                ];

            return $valid
                ? MockResponse::make(['id' => 9, 'name' => 'cidarr', 'implementation' => 'Webhook', 'fields' => [['name' => 'url', 'value' => $expectedUrl]]], 201)
                : MockResponse::make(status: 400);
        },
    ]);

    $this->postJson(route('settings.arr.webhook', ['radarr', $connection]), ['cidarr_url' => 'http://cidarr:5656/'])
        ->assertOk()
        ->assertJson([
            'successful' => true,
            'action' => 'created',
            'message' => 'Created webhook "cidarr" in Radarr 4K.',
        ]);

    expect($connection->fresh()?->cidarr_url)->toBe('http://cidarr:5656');
});

test('updates an existing cidarr webhook in Sonarr and preserves its tags', function () {
    $connection = ArrConnection::factory()->sonarr()->create(['name' => 'Sonarr', 'url' => 'http://sonarr:8989', 'api_version' => 'v3']);
    $apiKey = app(EnsureApiKey::class)->handle();
    $expectedUrl = "http://cidarr:5656/api/v1/webhook/{$connection->id}?apikey={$apiKey}";

    Saloon::fake([
        'http://sonarr:8989/api/v3/notification' => MockResponse::make([
            [
                'id' => 12,
                'name' => 'cidarr',
                'implementation' => 'Webhook',
                'tags' => [5],
                'fields' => [['name' => 'url', 'value' => "http://cidarr:5656/api/v1/webhook/{$connection->id}?apikey=oldkey"]],
            ],
        ]),
        'http://sonarr:8989/api/v3/notification/12' => function (PendingRequest $request) use ($expectedUrl): MockResponse {
            $body = $request->body()?->all() ?? [];
            $valid = ($body['id'] ?? null) === 12
                && ($body['tags'] ?? null) === [5]
                && ($body['onSeriesAdd'] ?? false) === true
                && ($body['onSeriesDelete'] ?? false) === true
                && ($body['onEpisodeFileDelete'] ?? false) === true
                && ($body['onEpisodeFileDeleteForUpgrade'] ?? false) === true;

            return $valid
                ? MockResponse::make(['id' => 12, 'name' => 'cidarr', 'implementation' => 'Webhook', 'tags' => [5], 'fields' => [['name' => 'url', 'value' => $expectedUrl]]], 202)
                : MockResponse::make(status: 400);
        },
    ]);

    $this->postJson(route('settings.arr.webhook', ['sonarr', $connection]), ['cidarr_url' => 'http://cidarr:5656'])
        ->assertOk()
        ->assertJson([
            'successful' => true,
            'action' => 'updated',
            'message' => 'Updated webhook "cidarr" in Sonarr.',
        ]);
});

test('explains a failed webhook setup and hints about localhost in Docker', function () {
    $connection = ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_version' => 'v3']);

    Saloon::fake([
        GetNotifications::class => MockResponse::make([]),
        AddNotification::class => MockResponse::make([
            ['propertyName' => 'Url', 'errorMessage' => 'Unable to send test message: Connection refused'],
        ], 400),
    ]);

    $this->postJson(route('settings.arr.webhook', ['radarr', $connection]), [
        'cidarr_url' => 'http://localhost:5656',
    ])
        ->assertOk()
        ->assertJson(['successful' => false])
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Unable to send test message')
            && str_contains($message, 'http://cidarr:5656'));
});

test('queues an initial library import when an enabled connection is added or first enabled', function () {
    Queue::fake();
    fakeWorkingRadarr();

    $this->post(route('settings.arr.store', 'radarr'), [
        'name' => 'Radarr 4K',
        'url' => 'http://radarr:7878',
        'api_key' => 'radarr-secret',
        'enabled' => true,
        'setup_webhook' => false,
    ])->assertSessionHasNoErrors();

    $enabled = ArrConnection::query()->sole();
    Queue::assertPushed(SyncArrLibraryJob::class, fn (SyncArrLibraryJob $job): bool => $job->arrConnectionId === $enabled->id);

    Queue::fake();

    $this->post(route('settings.arr.store', 'radarr'), [
        'name' => 'Radarr Disabled',
        'url' => 'http://radarr2:7878',
        'api_key' => 'radarr-secret',
        'enabled' => false,
    ])->assertSessionHasNoErrors();

    Queue::assertNothingPushed();

    $disabled = ArrConnection::query()->where('name', 'Radarr Disabled')->sole();
    fakeWorkingRadarr();

    $this->put(route('settings.arr.update', ['radarr', $disabled]), [
        'name' => 'Radarr Disabled',
        'url' => 'http://radarr2:7878',
        'api_key' => '',
        'enabled' => true,
    ])->assertSessionHasNoErrors();

    Queue::assertPushed(SyncArrLibraryJob::class, fn (SyncArrLibraryJob $job): bool => $job->arrConnectionId === $disabled->id);
});

test('the test button appends a Docker hint when localhost cannot be reached', function () {
    Saloon::fake([
        GetApiInfo::class => MockResponse::make()->throw(
            fn (PendingRequest $request): FatalRequestException => new FatalRequestException(
                new ConnectException(
                    'cURL error 7: Failed to connect to localhost port 7878 after 1 ms: Connection refused (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)',
                    new PsrRequest('GET', 'http://localhost:7878/api'),
                ),
                $request,
            ),
        ),
    ]);

    $this->postJson(route('settings.arr.test', 'radarr'), [
        'url' => 'http://localhost:7878',
        'api_key' => 'key',
    ])
        ->assertOk()
        ->assertJson(['successful' => false])
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Connection refused.')
            && str_contains($message, 'http://radarr:7878'));
});

test('updates the webhook on save when update_webhook is requested after changing cidarr_url', function () {
    $connection = ArrConnection::factory()->create([
        'name' => 'Radarr 4K',
        'url' => 'http://radarr:7878',
        'cidarr_url' => 'http://cidarr:5656',
        'api_version' => 'v3',
    ]);
    $apiKey = app(EnsureApiKey::class)->handle();
    $expectedUrl = "https://cidarr.lan/api/v1/webhook/{$connection->id}?apikey={$apiKey}";
    $webhookUpdated = false;

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr 4K', 'version' => '7.0.3.10918']),
        GetRootFolders::class => MockResponse::make([['path' => '/movies', 'accessible' => true, 'freeSpace' => 1000]]),
        GetNotifications::class => MockResponse::make([[
            'id' => 7,
            'name' => 'Cidarr',
            'implementation' => 'Webhook',
            'tags' => [],
            'fields' => [['name' => 'url', 'value' => "http://cidarr:5656/api/v1/webhook/{$connection->id}?apikey={$apiKey}"]],
        ]]),
        UpdateNotification::class => function (PendingRequest $request) use ($expectedUrl, &$webhookUpdated): MockResponse {
            $body = $request->body()?->all() ?? [];
            $webhookUpdated = ($body['fields'][0]['value'] ?? null) === $expectedUrl;

            return MockResponse::make(['id' => 7, 'name' => 'Cidarr', 'implementation' => 'Webhook'], 202);
        },
    ]);

    $this->from(route('settings.arr.index', 'radarr'))
        ->put(route('settings.arr.update', ['radarr', $connection]), [
            'name' => 'Radarr 4K',
            'url' => 'http://radarr:7878',
            'cidarr_url' => 'https://cidarr.lan/',
            'api_key' => '',
            'enabled' => true,
            'update_webhook' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.arr.index', 'radarr'))
        ->assertInertiaFlash('toast.type', 'success');

    expect($connection->fresh()?->cidarr_url)->toBe('https://cidarr.lan')
        ->and($webhookUpdated)->toBeTrue();
});

test('keeps saved connection and flashes a warning when update_webhook fails on edit', function () {
    $connection = ArrConnection::factory()->create([
        'name' => 'Radarr 4K',
        'url' => 'http://radarr:7878',
        'cidarr_url' => 'http://cidarr:5656',
        'api_version' => 'v3',
    ]);

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr 4K', 'version' => '7.0.3.10918']),
        GetRootFolders::class => MockResponse::make([['path' => '/movies', 'accessible' => true, 'freeSpace' => 1000]]),
        GetNotifications::class => MockResponse::make([]),
        AddNotification::class => MockResponse::make([
            ['propertyName' => 'Url', 'errorMessage' => 'Unable to send test message: Connection refused'],
        ], 400),
    ]);

    $this->from(route('settings.arr.index', 'radarr'))
        ->put(route('settings.arr.update', ['radarr', $connection]), [
            'name' => 'Radarr 4K',
            'url' => 'http://radarr:7878',
            'cidarr_url' => 'http://localhost:5656',
            'api_key' => '',
            'enabled' => true,
            'update_webhook' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.arr.index', 'radarr'))
        ->assertInertiaFlash('toast.type', 'warning');

    expect($connection->fresh()?->cidarr_url)->toBe('http://localhost:5656');
});

test('exposes missing and unwritable root folders via deferred rootFolderIssues prop', function () {
    Storage::fake();
    Storage::makeDirectory('existing-movies');
    $existingPath = Storage::path('existing-movies');

    $readOnlyPath = sys_get_temp_dir().'/cidarr-arr-ro-'.Str::uuid();
    File::makeDirectory($readOnlyPath, 0755, true);
    File::chmod($readOnlyPath, 0555);

    try {
        $radarr = ArrConnection::factory()->create(['name' => 'Radarr 4K', 'url' => 'http://radarr:7878']);
        ArrConnection::factory()->create(['name' => 'Disabled Radarr', 'url' => 'http://radarr-off:7878', 'enabled' => false]);

        $rootFolders = [
            ['path' => $existingPath, 'accessible' => true],
            ['path' => '/unmapped-movies', 'accessible' => true],
        ];

        if (posix_getuid() !== 0) {
            $rootFolders[] = ['path' => $readOnlyPath, 'accessible' => true];
        }

        Saloon::fake([
            GetApiInfo::class => MockResponse::make(['current' => 'v3']),
            GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr 4K', 'version' => '5.0.0']),
            GetRootFolders::class => MockResponse::make($rootFolders),
            GetNotifications::class => MockResponse::make([]),
        ]);

        $expected = [
            [
                'arrConnectionId' => $radarr->id,
                'connectionName' => 'Radarr 4K',
                'remotePath' => '/unmapped-movies',
                'localPath' => '/unmapped-movies',
                'issue' => 'missing',
            ],
        ];

        if (posix_getuid() !== 0) {
            $expected[] = [
                'arrConnectionId' => $radarr->id,
                'connectionName' => 'Radarr 4K',
                'remotePath' => $readOnlyPath,
                'localPath' => $readOnlyPath,
                'issue' => 'unwritable',
            ];
        }

        $this->get(route('settings.arr.index', 'radarr'))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('rootFolderIssues')
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where('rootFolderIssues', $expected),
                ),
            );
    } finally {
        File::chmod($readOnlyPath, 0755);
        File::deleteDirectory($readOnlyPath);
    }
});

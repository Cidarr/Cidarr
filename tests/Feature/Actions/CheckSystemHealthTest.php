<?php

use App\Actions\CheckSystemHealth;
use App\Actions\EnsureApiKey;
use App\Console\Commands\RunEncoder;
use App\Data\HealthCheck;
use App\Data\MediaManagementSettings;
use App\Enums\ArrType;
use App\Enums\ConversionStatus;
use App\Http\Integrations\Arr\Requests\GetApiInfo;
use App\Http\Integrations\Arr\Requests\GetNamingConfig;
use App\Http\Integrations\Arr\Requests\GetNotifications;
use App\Http\Integrations\Arr\Requests\GetRootFolders;
use App\Http\Integrations\Arr\Requests\GetSystemStatus;
use App\Http\Integrations\MediaBrowser\Requests\GetVirtualFolders;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use App\Models\Conversion;
use App\Models\ServiceConnection;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    config(['cidarr.ffmpeg' => PHP_BINARY, 'cidarr.ffprobe' => PHP_BINARY, 'cidarr.vmaf' => PHP_BINARY, 'cidarr.av_scenechange' => PHP_BINARY]);
});

/**
 * @param  array<int, string>  $rootFolders
 * @param  array<int, array<string, mixed>>|null  $notifications
 * @param  array<string, mixed>|null  $namingConfig
 */
function fakeRadarrForHealth(array $rootFolders, ?array $notifications = null, ?array $namingConfig = null): void
{
    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr', 'version' => '5.0.0']),
        GetRootFolders::class => MockResponse::make(collect($rootFolders)->map(fn (string $path): array => ['path' => $path, 'accessible' => true])->all()),
        GetNotifications::class => MockResponse::make($notifications ?? []),
        GetNamingConfig::class => MockResponse::make($namingConfig ?? [
            'renameMovies' => false,
            'standardMovieFormat' => '{Movie Title} ({Release Year})',
            'movieFolderFormat' => '{Movie Title} ({Release Year})',
        ]),
    ]);
}

/**
 * @return array<int, array<string, mixed>>
 */
function cidarrWebhookFor(ArrConnection $connection): array
{
    $apiKey = app(EnsureApiKey::class)->handle();

    $triggers = $connection->type === ArrType::Sonarr
        ? [
            'onDownload' => true,
            'onUpgrade' => true,
            'onRename' => true,
            'onSeriesAdd' => true,
            'onSeriesDelete' => true,
            'onEpisodeFileDelete' => true,
            'onEpisodeFileDeleteForUpgrade' => true,
        ]
        : [
            'onDownload' => true,
            'onUpgrade' => true,
            'onRename' => true,
            'onMovieAdded' => true,
            'onMovieDelete' => true,
            'onMovieFileDelete' => true,
            'onMovieFileDeleteForUpgrade' => true,
        ];

    return [[
        'id' => 1,
        'name' => 'Cidarr',
        'implementation' => 'Webhook',
        ...$triggers,
        'fields' => [
            ['name' => 'url', 'value' => "http://cidarr:5656/api/v1/webhook/{$connection->id}?apikey={$apiKey}"],
            ['name' => 'method', 'value' => 1],
        ],
    ]];
}

/**
 * @return array<int, array{type: string, message: string, link: ?string}>
 */
function healthChecks(): array
{
    Process::fake(systemToolFakes());

    return app(CheckSystemHealth::class)->handle()->checks->map(fn (HealthCheck $check): array => $check->toArray())->all();
}

test('reports no issues for a reachable connection with existing root folders and a configured webhook', function () {
    Storage::fake();
    Storage::makeDirectory('movies');
    $connection = ArrConnection::factory()->create();
    fakeRadarrForHealth([Storage::path('movies')], cidarrWebhookFor($connection));

    Process::fake(systemToolFakes());

    $report = app(CheckSystemHealth::class)->handle();

    expect($report->checks)->toBeEmpty()
        ->and($report->rootFolders->all())->toBe([Storage::path('movies')]);
});

test('warns when no Sonarr or Radarr connection is enabled', function () {
    ArrConnection::factory()->create(['enabled' => false]);

    expect(healthChecks())->toBe([[
        'type' => 'warning',
        'message' => 'No Sonarr or Radarr connection is enabled. Cidarr converts files when Sonarr or Radarr imports them, so add one in Settings → Sonarr or Settings → Radarr.',
        'link' => '/settings',
    ]]);
});

test('reports a missing ffmpeg or ffprobe as an error', function () {
    config(['cidarr.ffprobe' => '/nowhere/ffprobe']);
    ArrConnection::factory()->create(['enabled' => false]);

    expect(healthChecks()[0])->toBe([
        'type' => 'error',
        'message' => "ffprobe was not found at /nowhere/ffprobe. Cidarr can't check or convert files without it.",
        'link' => null,
    ]);
});

test('reports a connection Cidarr can not reach', function () {
    $connection = ArrConnection::factory()->create(['name' => 'Radarr 4K', 'url' => 'http://radarr-4k:7878']);
    Saloon::fake([GetApiInfo::class => MockResponse::make(status: 401)]);

    expect(healthChecks())->toBe([[
        'type' => 'error',
        'message' => "Unable to communicate with Radarr 4K. Radarr rejected the API key. Copy it from Radarr's Settings → General → Security.",
        'link' => '/settings/radarr',
    ]]);
});

test('reports root folders that do not exist inside Cidarr, mentioning the mapping when one applies', function () {
    Storage::fake();
    $connection = ArrConnection::factory()->create(['name' => 'Radarr']);
    ArrPathMapping::factory()->create(['arr_connection_id' => $connection->id, 'remote_path' => '/movies', 'local_path' => Storage::path('gone')]);
    fakeRadarrForHealth(['/movies', '/films'], cidarrWebhookFor($connection));

    expect(collect(healthChecks())->pluck('message')->all())->toBe([
        'The Remote Path Mapping for /movies on Radarr points to '.Storage::path('gone').', but that folder does not exist inside Cidarr. Review your remote path mappings and container volume settings.',
        'Radarr root folder /movies maps to '.Storage::path('gone').', but that folder does not exist inside Cidarr. Review your remote path mappings and container volume settings.',
        'Radarr root folder /films does not exist inside Cidarr. Likely missing remote path mapping; review your remote path mappings and container volume settings.',
    ]);
});

test('reports a root folder Cidarr can not write to', function () {
    $movies = sys_get_temp_dir().'/cidarr-ro-'.Str::uuid();
    File::makeDirectory($movies, 0755, true);
    File::chmod($movies, 0555);

    try {
        $connection = ArrConnection::factory()->create(['name' => 'Radarr']);
        fakeRadarrForHealth([$movies], cidarrWebhookFor($connection));

        expect(healthChecks())->toBe([[
            'type' => 'error',
            'message' => "Cidarr can't write to {$movies} (Radarr root folder), so converted files can't replace the originals. Make sure the volume isn't mounted read-only and that PUID/PGID can write to it.",
            'link' => '/settings/radarr',
        ]]);
    } finally {
        File::chmod($movies, 0755);
        File::deleteDirectory($movies);
    }
})->skip(fn (): bool => posix_getuid() === 0, 'root can write to read-only folders');

test('warns about a missing or outdated webhook', function (bool $hasOutdatedWebhook, string $message) {
    Storage::fake();
    Storage::makeDirectory('movies');
    $connection = ArrConnection::factory()->create(['name' => 'Radarr']);
    $webhook = cidarrWebhookFor($connection);
    $webhook[0]['onRename'] = false;
    fakeRadarrForHealth([Storage::path('movies')], $hasOutdatedWebhook ? $webhook : []);

    expect(healthChecks())->toBe([['type' => 'warning', 'message' => $message, 'link' => '/settings/radarr']]);
})->with([
    'missing' => [false, "Radarr has no Cidarr webhook, so Cidarr doesn't hear about its imports. Set it up in Settings → Radarr."],
    'outdated' => [true, 'The Cidarr webhook in Radarr is out of date: Missing required triggers: On Rename. Update it in Settings → Radarr.'],
]);

test('lists errors before warnings', function () {
    Storage::fake();
    $connection = ArrConnection::factory()->create(['name' => 'Radarr']);
    fakeRadarrForHealth(['/films']);

    expect(collect(healthChecks())->pluck('type')->all())->toBe(['error', 'warning']);
});

test('warns about recent webhook files Cidarr could not find until a mapping makes them reachable', function () {
    Storage::fake();
    $connection = ArrConnection::factory()->create(['name' => 'Radarr', 'enabled' => false]);
    ArrConnection::factory()->create(['enabled' => false]);
    Conversion::factory()->create([
        'arr_connection_id' => $connection->id,
        'path' => '/movies/Arrival.mkv',
        'arr_path' => '/movies/Arrival.mkv',
        'status' => ConversionStatus::Failed,
        'finished_at' => now()->subHour(),
    ]);

    expect(app(CheckSystemHealth::class)->latest()->pluck('message')->all())->toContain(
        "Cidarr couldn't find /movies/Arrival.mkv from Radarr. Likely missing or incorrect remote path mapping.",
    );

    Storage::put('data/movies/Arrival.mkv', 'video');
    ArrPathMapping::factory()->create(['arr_connection_id' => $connection->id, 'remote_path' => '/movies', 'local_path' => Storage::path('data/movies')]);

    expect(app(CheckSystemHealth::class)->latest()->pluck('message')->all())->each->not->toContain("couldn't find");
});

test('does not warn about missing files that are old, already started converting, or were sent again later', function () {
    $connection = ArrConnection::factory()->create(['enabled' => false]);
    $failed = ['arr_connection_id' => $connection->id, 'status' => ConversionStatus::Failed];

    Conversion::factory()->create([...$failed, 'arr_path' => '/movies/Old.mkv', 'finished_at' => now()->subDays(2)]);
    Conversion::factory()->create([...$failed, 'arr_path' => '/movies/Corrupt.mkv', 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinute()]);
    Conversion::factory()->create([...$failed, 'arr_path' => '/movies/Again.mkv', 'finished_at' => now()->subHour()]);
    Conversion::factory()->create(['arr_connection_id' => $connection->id, 'arr_path' => '/movies/Again.mkv', 'status' => ConversionStatus::Done]);

    expect(app(CheckSystemHealth::class)->latest()->pluck('message')->all())->each->not->toContain("couldn't find");
});

test('counts several missing files in one warning', function () {
    $connection = ArrConnection::factory()->create(['enabled' => false]);

    Conversion::factory()->count(2)->sequence(['arr_path' => '/tv/a.mkv'], ['arr_path' => '/tv/b.mkv'])->create([
        'arr_connection_id' => $connection->id,
        'status' => ConversionStatus::Failed,
        'finished_at' => now(),
    ]);

    expect(app(CheckSystemHealth::class)->latest()->firstWhere('link', '/activity/history?status=failed')?->message)
        ->toBe("Cidarr couldn't find 2 files from Sonarr or Radarr in the last 24 hours. Likely missing or incorrect remote path mappings.");
});

test('keeps the last arr results for the sidebar until the connection is checked again or deleted', function () {
    Storage::fake();
    Storage::makeDirectory('movies');
    $connection = ArrConnection::factory()->create(['name' => 'Radarr']);
    Saloon::fake([GetApiInfo::class => MockResponse::make(status: 401)]);

    Process::fake(systemToolFakes());
    app(CheckSystemHealth::class)->handle();

    $latestMessages = fn (): array => app(CheckSystemHealth::class)->latest()->pluck('message')->all();
    $unreachable = "Unable to communicate with Radarr. Radarr rejected the API key. Copy it from Radarr's Settings → General → Security.";

    ArrPathMapping::factory()->create(['arr_connection_id' => $connection->id, 'local_path' => Storage::path('movies')]);
    $connection->update(['url' => 'http://radarr-new:7878']);

    expect($latestMessages())->toBe([$unreachable]);

    fakeRadarrForHealth([Storage::path('movies')], cidarrWebhookFor($connection));
    app(CheckSystemHealth::class)->checkConnection($connection);

    expect($latestMessages())->toBe([]);

    Saloon::fake([GetApiInfo::class => MockResponse::make(status: 401)]);
    app(CheckSystemHealth::class)->checkConnection($connection);
    $connection->delete();
    ArrConnection::factory()->create(['name' => 'Sonarr', 'enabled' => false]);

    expect($latestMessages())->not->toContain($unreachable);
});

test('includes the system tool checks and keeps them for the sidebar', function () {
    ArrConnection::factory()->create(['enabled' => false]);
    Process::fake(systemToolFakes(hasTonemapx: false));

    $tonemapxMissing = 'ffmpeg at '.PHP_BINARY." has no tonemapx filter, so Cidarr can't convert HDR or Dolby Vision files.";

    expect(app(CheckSystemHealth::class)->handle()->checks->pluck('message')->all())->toContain($tonemapxMissing)
        ->and(app(CheckSystemHealth::class)->latest()->pluck('message')->all())->toContain($tonemapxMissing);
});

test('reports low disk space when free space is below the configured minimum and caches it for the sidebar', function () {
    Storage::fake();
    Storage::makeDirectory('config');
    config(['cidarr.config_folder' => Storage::path('config')]);
    Setting::write(MediaManagementSettings::MINIMUM_FREE_SPACE_MB, '100000000');

    ArrConnection::factory()->create(['enabled' => false]);
    Process::fake([
        ...systemToolFakes(),
        "'findmnt' '--target'*" => Process::result(output: Storage::path('config')."\n"),
    ]);

    $checks = app(CheckSystemHealth::class)->handle()->checks;
    $diskError = $checks->firstWhere('link', '/settings/mediamanagement?advanced=1');

    expect($diskError?->type->value)->toBe('error')
        ->and($diskError?->message)->toContain(Storage::path('config'), 'below the configured minimum')
        ->and(app(CheckSystemHealth::class)->latest()->pluck('message')->all())->toContain($diskError?->message);

    Setting::write(MediaManagementSettings::SKIP_FREE_SPACE_CHECK, '1');

    expect(app(CheckSystemHealth::class)->handle()->checks->firstWhere('link', '/settings/mediamanagement?advanced=1'))->toBeNull();
});

test('reports when the encoder is not running while queued conversions are waiting', function () {
    ArrConnection::factory()->create(['enabled' => false]);
    Conversion::factory()->create([
        'status' => ConversionStatus::Queued,
        'created_at' => now()->subSeconds(30),
    ]);

    expect(app(CheckSystemHealth::class)->latest()->firstWhere('link', '/activity/queue'))->toBeNull();

    Conversion::factory()->create([
        'status' => ConversionStatus::Queued,
        'created_at' => now()->subMinutes(2),
    ]);

    $check = app(CheckSystemHealth::class)->latest()->firstWhere('link', '/activity/queue');

    expect($check?->type->value)->toBe('error')
        ->and($check?->message)->toContain('encoder service');

    Cache::put(RunEncoder::HEARTBEAT_CACHE_KEY, now()->timestamp, RunEncoder::HEARTBEAT_TTL_SECONDS);

    expect(app(CheckSystemHealth::class)->latest()->firstWhere('link', '/activity/queue'))->toBeNull();
});

test('warns when Radarr or Sonarr file naming includes MediaInfo tokens while renaming is enabled', function () {
    Storage::fake();
    Storage::makeDirectory('movies');
    $radarr = ArrConnection::factory()->create(['name' => 'Radarr']);

    fakeRadarrForHealth([Storage::path('movies')], cidarrWebhookFor($radarr), [
        'renameMovies' => true,
        'standardMovieFormat' => '{Movie CleanTitle} ({Release Year}) [{MediaInfo VideoCodec}][{MediaInfo AudioCodec}][{MediaInfo VideoDynamicRange}]',
        'movieFolderFormat' => '{Movie CleanTitle} ({Release Year})',
    ]);

    expect(healthChecks())->toBe([[
        'type' => 'warning',
        'message' => 'Radarr includes MediaInfo tokens ({MediaInfo VideoCodec}, {MediaInfo AudioCodec}, {MediaInfo VideoDynamicRange}) in its file naming format. After Cidarr converts a file, those tags in the filename go stale and renaming can cause Custom Formats to re-download the original release. Remove MediaInfo tokens in Radarr under Settings → Media Management.',
        'link' => '/settings/radarr',
    ]]);

    fakeRadarrForHealth([Storage::path('movies')], cidarrWebhookFor($radarr), [
        'renameMovies' => false,
        'standardMovieFormat' => '{Movie CleanTitle} ({Release Year}) [{MediaInfo VideoCodec}]',
    ]);

    expect(healthChecks())->toBe([]);

    $radarr->delete();
    Storage::makeDirectory('tv');
    $sonarr = ArrConnection::factory()->create(['type' => ArrType::Sonarr, 'name' => 'Sonarr']);

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Sonarr', 'instanceName' => 'Sonarr', 'version' => '4.0.0']),
        GetRootFolders::class => MockResponse::make([['path' => Storage::path('tv'), 'accessible' => true]]),
        GetNotifications::class => MockResponse::make(cidarrWebhookFor($sonarr)),
        GetNamingConfig::class => MockResponse::make([
            'renameEpisodes' => true,
            'standardEpisodeFormat' => '{Series Title} - S{season:00}E{episode:00}',
            'animeEpisodeFormat' => '{Series Title} - S{season:00}E{episode:00} [{MediaInfo Simple}]',
        ]),
    ]);

    expect(healthChecks())->toBe([[
        'type' => 'warning',
        'message' => 'Sonarr includes MediaInfo token ({MediaInfo Simple}) in its file naming format. After Cidarr converts a file, those tags in the filename go stale and renaming can cause Custom Formats to re-download the original release. Remove MediaInfo tokens in Sonarr under Settings → Media Management.',
        'link' => '/settings/sonarr',
    ]]);
});

test('ignores naming config errors gracefully without breaking health checks', function () {
    Storage::fake();
    Storage::makeDirectory('movies');
    $connection = ArrConnection::factory()->create(['name' => 'Radarr']);

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr', 'version' => '5.0.0']),
        GetRootFolders::class => MockResponse::make([['path' => Storage::path('movies'), 'accessible' => true]]),
        GetNotifications::class => MockResponse::make(cidarrWebhookFor($connection)),
        GetNamingConfig::class => MockResponse::make(status: 500),
    ]);

    expect(healthChecks())->toBe([]);
});

test('reports a media server that cannot be updated', function () {
    ServiceConnection::factory()->mediaServer()->create(['name' => 'Living room']);
    Saloon::fake([GetVirtualFolders::class => MockResponse::make(status: 401)]);

    expect(collect(healthChecks())->firstWhere('link', route('settings.connect.index', absolute: false)))
        ->message->toBe("Updating Living room fails. Jellyfin rejected the API key. Create one in Jellyfin's settings under API Keys.");
});

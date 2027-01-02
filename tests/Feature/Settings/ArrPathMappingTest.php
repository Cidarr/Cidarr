<?php

use App\Actions\MapArrPath;
use App\Enums\MediaFileStatus;
use App\Http\Integrations\Arr\Requests\GetApiInfo;
use App\Http\Integrations\Arr\Requests\GetNotifications;
use App\Http\Integrations\Arr\Requests\GetRootFolders;
use App\Http\Integrations\Arr\Requests\GetSystemStatus;
use App\Jobs\AnalyseLibraryFileJob;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use App\Models\MediaFile;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('maps remote and local paths on directory boundaries using the longest matching prefix', function () {
    $radarr = ArrConnection::factory()->create();
    ArrPathMapping::factory()->create([
        'arr_connection_id' => $radarr->id,
        'remote_path' => '/movies',
        'local_path' => '/data/movies',
    ]);
    ArrPathMapping::factory()->create([
        'arr_connection_id' => $radarr->id,
        'remote_path' => '/movies/kids',
        'local_path' => '/data/family',
    ]);

    $mapper = app(MapArrPath::class);

    expect($mapper->toLocal($radarr, '/movies/Arrival (2016)/Arrival.mkv'))->toBe('/data/movies/Arrival (2016)/Arrival.mkv')
        ->and($mapper->toLocal($radarr, '/movies/kids/Hoppers.mkv'))->toBe('/data/family/Hoppers.mkv')
        ->and($mapper->toLocal($radarr, '/movies-4k/Arrival.mkv'))->toBe('/movies-4k/Arrival.mkv')
        ->and($mapper->toRemote($radarr, '/data/movies/Arrival (2016)/Arrival.mkv'))->toBe('/movies/Arrival (2016)/Arrival.mkv');
});

test('validates local path existence, non-root, per-connection uniqueness, and trims trailing slashes', function () {
    Storage::fake();
    Storage::makeDirectory('movies');
    $localMovies = Storage::path('movies');

    $radarr1 = ArrConnection::factory()->create(['name' => 'Radarr 1080p']);
    $radarr2 = ArrConnection::factory()->create(['name' => 'Radarr 4K']);

    $this->post(route('settings.arr.path-mappings.store', 'radarr'), [
        'arr_connection_id' => $radarr1->id,
        'remote_path' => '/movies',
        'local_path' => '/does/not/exist/in/cidarr',
    ])->assertSessionHasErrors('local_path');

    $this->post(route('settings.arr.path-mappings.store', 'radarr'), [
        'arr_connection_id' => $radarr1->id,
        'remote_path' => '/movies',
        'local_path' => '/',
    ])->assertSessionHasErrors('local_path');

    ArrPathMapping::factory()->create([
        'arr_connection_id' => $radarr1->id,
        'remote_path' => '/movies',
        'local_path' => $localMovies,
    ]);

    $this->post(route('settings.arr.path-mappings.store', 'radarr'), [
        'arr_connection_id' => $radarr1->id,
        'remote_path' => '/movies',
        'local_path' => $localMovies,
    ])->assertSessionHasErrors('remote_path');

    $this->post(route('settings.arr.path-mappings.store', 'radarr'), [
        'arr_connection_id' => $radarr2->id,
        'remote_path' => '/movies/',
        'local_path' => "{$localMovies}/",
    ])->assertSessionHasNoErrors();

    $this->get(route('settings.arr.index', 'radarr'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('pathMappings', 2)
            ->where('pathMappings.1.remotePath', '/movies')
            ->where('pathMappings.1.localPath', $localMovies),
        );
});

test('does not touch path mappings through the page of the other arr', function () {
    Storage::fake();
    Storage::makeDirectory('movies');
    $localMovies = Storage::path('movies');

    $radarr = ArrConnection::factory()->create();
    $mapping = ArrPathMapping::factory()->create([
        'arr_connection_id' => $radarr->id,
        'remote_path' => '/movies',
        'local_path' => $localMovies,
    ]);

    $this->post(route('settings.arr.path-mappings.store', 'sonarr'), [
        'arr_connection_id' => $radarr->id,
        'remote_path' => '/tv',
        'local_path' => $localMovies,
    ])->assertSessionHasErrors('arr_connection_id');

    $this->delete(route('settings.arr.path-mappings.destroy', ['sonarr', $mapping]))
        ->assertNotFound();

    expect(ArrPathMapping::query()->count())->toBe(1);
});

test('connection test checks whether mapped root folders exist inside cidarr', function () {
    Storage::fake();
    Storage::makeDirectory('movies');
    $localMovies = Storage::path('movies');

    $radarr = ArrConnection::factory()->create();
    ArrPathMapping::factory()->create([
        'arr_connection_id' => $radarr->id,
        'remote_path' => '/movies',
        'local_path' => $localMovies,
    ]);

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr', 'version' => '7.0.3']),
        GetRootFolders::class => MockResponse::make([
            ['path' => '/movies', 'accessible' => true, 'freeSpace' => 1000],
            ['path' => '/unmapped', 'accessible' => true, 'freeSpace' => 1000],
        ]),
    ]);

    $this->postJson(route('settings.arr.test', 'radarr'), [
        'url' => 'http://radarr:7878',
        'connection_id' => $radarr->id,
    ])
        ->assertOk()
        ->assertJson([
            'successful' => true,
            'rootFolders' => [
                ['path' => '/movies', 'localPath' => $localMovies, 'accessible' => true, 'existsInCidarr' => true],
                ['path' => '/unmapped', 'localPath' => '/unmapped', 'accessible' => true, 'existsInCidarr' => false],
            ],
        ]);
});

test('reports whether each mapping actually works for the arr root folders', function () {
    Storage::fake();
    Storage::makeDirectory('data/tv');
    Storage::makeDirectory('data/anime');
    Storage::makeDirectory('data/spare');

    $sonarr = ArrConnection::factory()->sonarr()->create();
    $disabled = ArrConnection::factory()->sonarr()->create(['enabled' => false]);
    $working = ArrPathMapping::factory()->create(['arr_connection_id' => $sonarr->id, 'remote_path' => '/tv', 'local_path' => Storage::path('data/tv')]);
    $broken = ArrPathMapping::factory()->create(['arr_connection_id' => $sonarr->id, 'remote_path' => '/anime', 'local_path' => Storage::path('data/spare')]);
    $unused = ArrPathMapping::factory()->create(['arr_connection_id' => $sonarr->id, 'remote_path' => '/music', 'local_path' => Storage::path('data/anime')]);
    $offline = ArrPathMapping::factory()->create(['arr_connection_id' => $disabled->id, 'remote_path' => '/tv', 'local_path' => Storage::path('data/tv')]);

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Sonarr', 'instanceName' => 'Sonarr', 'version' => '4.0.0']),
        GetRootFolders::class => MockResponse::make([
            ['path' => '/tv', 'accessible' => true],
            ['path' => '/anime/shows', 'accessible' => true],
        ]),
        GetNotifications::class => MockResponse::make([]),
    ]);

    $this->get(route('settings.arr.index', 'sonarr'))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('pathMappingStatuses')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where("pathMappingStatuses.{$working->id}", ['state' => 'ok', 'reason' => null])
                ->where("pathMappingStatuses.{$broken->id}", [
                    'state' => 'broken',
                    'reason' => 'Sonarr root folder /anime/shows maps to '.Storage::path('data/spare/shows').', which does not exist inside Cidarr.',
                ])
                ->where("pathMappingStatuses.{$unused->id}", ['state' => 'unused', 'reason' => 'No Sonarr root folder is inside /music.'])
                ->where("pathMappingStatuses.{$offline->id}", ['state' => 'ok', 'reason' => null]),
            ),
        );
});

test('reports a mapping whose local folder is gone, or whose arr can not be reached', function () {
    Storage::fake();
    Storage::makeDirectory('data/tv');

    $sonarr = ArrConnection::factory()->sonarr()->create();
    $gone = ArrPathMapping::factory()->create(['arr_connection_id' => $sonarr->id, 'remote_path' => '/films', 'local_path' => '/nowhere/films']);
    $unknown = ArrPathMapping::factory()->create(['arr_connection_id' => $sonarr->id, 'remote_path' => '/tv', 'local_path' => Storage::path('data/tv')]);

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(status: 503),
        GetNotifications::class => MockResponse::make(status: 503),
    ]);

    $this->get(route('settings.arr.index', 'sonarr'))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where("pathMappingStatuses.{$gone->id}", ['state' => 'missing', 'reason' => '/nowhere/films does not exist inside Cidarr.'])
                ->where("pathMappingStatuses.{$unknown->id}", ['state' => 'unknown', 'reason' => "Cidarr can't reach Sonarr to check its root folders."]),
            ),
        );
});

test('loading the settings page re-checks its connections so the sidebar badge clears after fixing a mapping', function () {
    Storage::fake();
    Storage::makeDirectory('data/tv');
    $localTv = Storage::path('data/tv');
    config(['cidarr.ffmpeg' => PHP_BINARY, 'cidarr.ffprobe' => PHP_BINARY, 'cidarr.ffmpeg_version' => '8.1']);

    $sonarr = ArrConnection::factory()->sonarr()->create(['name' => 'Sonarr']);
    $mapping = ArrPathMapping::factory()->create(['arr_connection_id' => $sonarr->id, 'remote_path' => '/series', 'local_path' => $localTv]);

    Process::fake(systemToolFakes());
    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Sonarr', 'instanceName' => 'Sonarr', 'version' => '4.0.0']),
        GetRootFolders::class => MockResponse::make([['path' => '/tv', 'accessible' => true]]),
        GetNotifications::class => MockResponse::make([]),
    ]);

    $this->get(route('settings.arr.index', 'sonarr'))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload->has('pathMappingStatuses')));

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page->where('systemHealth.type', 'error'));

    $this->put(route('settings.arr.path-mappings.update', ['sonarr', $mapping]), [
        'arr_connection_id' => $sonarr->id,
        'remote_path' => '/tv',
        'local_path' => $localTv,
    ])->assertSessionHasNoErrors();

    $this->get(route('settings.arr.index', 'sonarr'))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload->where("pathMappingStatuses.{$mapping->id}.state", 'ok')));

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page->where('systemHealth.type', 'warning'));
});

test('remaps library media files and re-queues missing ones when a path mapping is added or updated', function () {
    Queue::fake();
    Storage::fake();
    Storage::makeDirectory('data/movies');
    $localMovies = Storage::path('data/movies');

    $radarr = ArrConnection::factory()->create();
    $missing = MediaFile::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => '/movies/Dune/Dune.mkv',
        'path' => '/movies/Dune/Dune.mkv',
        'status' => MediaFileStatus::Missing,
        'error' => 'Path does not exist.',
        'analysed_at' => now(),
    ]);
    $unaffected = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => '/other/Film.mp4',
        'path' => '/other/Film.mp4',
    ]);

    $this->post(route('settings.arr.path-mappings.store', 'radarr'), [
        'arr_connection_id' => $radarr->id,
        'remote_path' => '/movies',
        'local_path' => $localMovies,
    ])->assertSessionHasNoErrors();

    expect($missing->fresh()?->path)->toBe("{$localMovies}/Dune/Dune.mkv")
        ->and($missing->fresh()?->status)->toBe(MediaFileStatus::Pending)
        ->and($missing->fresh()?->error)->toBeNull()
        ->and($unaffected->fresh()?->status)->toBe(MediaFileStatus::MatchesProfile);

    Queue::assertPushed(AnalyseLibraryFileJob::class, 1);
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $missing->id);
});

<?php

use App\Actions\SyncArrLibrary;
use App\Enums\MediaFileStatus;
use App\Enums\ScheduledTask;
use App\Http\Integrations\Arr\Requests\GetEpisodeFiles;
use App\Http\Integrations\Arr\Requests\GetEpisodes;
use App\Http\Integrations\Arr\Requests\GetMovies;
use App\Http\Integrations\Arr\Requests\GetSeries;
use App\Jobs\AnalyseLibraryFileJob;
use App\Jobs\SyncArrLibraryJob;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Series;
use App\Models\TaskRun;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function radarrMoviePayload(int $id, string $title, ?array $file = null, array $overrides = []): array
{
    return [
        'id' => $id,
        'title' => $title,
        'sortTitle' => strtolower($title),
        'year' => 2024,
        'studio' => 'A24',
        'status' => 'released',
        'overview' => 'Movie overview.',
        'tmdbId' => 1000 + $id,
        'imdbId' => "tt000{$id}",
        'titleSlug' => "movie-{$id}",
        'path' => "/movies/{$title} (2024)",
        'rootFolderPath' => '/movies',
        'monitored' => true,
        'added' => '2026-01-15T12:00:00Z',
        'images' => [
            ['coverType' => 'fanart', 'remoteUrl' => 'https://image.tmdb.org/fanart.jpg'],
            ['coverType' => 'poster', 'remoteUrl' => "https://image.tmdb.org/poster-{$id}.jpg"],
        ],
        'hasFile' => $file !== null,
        'movieFile' => $file,
        ...$overrides,
    ];
}

test('syncs Radarr movies, maps paths, preserves managed, and follows upgrades, renames, and deletes', function () {
    Queue::fake();

    $radarr = ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_version' => 'v3']);
    ArrPathMapping::query()->create([
        'arr_connection_id' => $radarr->id,
        'remote_path' => '/movies',
        'local_path' => '/media/movies',
    ]);

    Saloon::fake([
        GetMovies::class => MockResponse::make([
            radarrMoviePayload(1, 'Dune', [
                'id' => 101,
                'path' => '/movies/Dune (2024)/Dune.mkv',
                'size' => 5_000_000_000,
                'quality' => ['quality' => ['name' => 'Bluray-1080p']],
            ]),
            radarrMoviePayload(2, 'Upcoming Movie', null),
        ]),
    ]);

    $summary = app(SyncArrLibrary::class)->syncConnection($radarr);

    expect($summary['movies'])->toBe(2)
        ->and($summary['queued_for_analysis'])->toBe(1);

    $dune = Movie::query()->where('arr_id', 1)->firstOrFail();
    $duneFile = $dune->mediaFile;

    expect($dune->title)->toBe('Dune')
        ->and($dune->poster_url)->toBe('https://image.tmdb.org/poster-1.jpg')
        ->and($dune->managed)->toBeTrue()
        ->and($duneFile)->not->toBeNull()
        ->and($duneFile?->arr_file_id)->toBe(101)
        ->and($duneFile?->arr_path)->toBe('/movies/Dune (2024)/Dune.mkv')
        ->and($duneFile?->path)->toBe('/media/movies/Dune (2024)/Dune.mkv')
        ->and($duneFile?->quality)->toBe('Bluray-1080p')
        ->and($duneFile?->status)->toBe(MediaFileStatus::Pending);

    $upcoming = Movie::query()->where('arr_id', 2)->firstOrFail();
    expect($upcoming->media_file_id)->toBeNull();

    Queue::assertPushed(AnalyseLibraryFileJob::class, 1);

    $dune->update(['managed' => false]);
    $duneFile?->update(['status' => MediaFileStatus::MatchesProfile, 'analysed_at' => now()]);

    Queue::fake();
    Saloon::fake([
        GetMovies::class => MockResponse::make([
            radarrMoviePayload(1, 'Dune: Part One', [
                'id' => 101,
                'path' => '/movies/Dune (2024)/Dune.mkv',
                'size' => 5_000_000_000,
                'quality' => ['quality' => ['name' => 'Bluray-1080p']],
            ]),
            radarrMoviePayload(2, 'Upcoming Movie', null),
        ]),
    ]);

    app(SyncArrLibrary::class)->syncConnection($radarr);

    expect($dune->fresh()?->title)->toBe('Dune: Part One')
        ->and($dune->fresh()?->managed)->toBeFalse()
        ->and($duneFile?->fresh()?->status)->toBe(MediaFileStatus::MatchesProfile);
    Queue::assertNothingPushed();

    Queue::fake();
    Saloon::fake([
        GetMovies::class => MockResponse::make([
            radarrMoviePayload(1, 'Dune: Part One', [
                'id' => 202,
                'path' => '/movies/Dune (2024)/Dune.Remux.mkv',
                'size' => 25_000_000_000,
                'quality' => ['quality' => ['name' => 'Remux-2160p']],
            ]),
        ]),
    ]);

    app(SyncArrLibrary::class)->syncConnection($radarr);

    $dune->refresh();

    expect(Movie::query()->count())->toBe(1)
        ->and(MediaFile::query()->count())->toBe(1)
        ->and($dune->managed)->toBeFalse()
        ->and($dune->mediaFile?->arr_file_id)->toBe(202)
        ->and($dune->mediaFile?->path)->toBe('/media/movies/Dune (2024)/Dune.Remux.mkv')
        ->and($dune->mediaFile?->status)->toBe(MediaFileStatus::Pending);

    Queue::assertPushed(AnalyseLibraryFileJob::class, 1);
});

test('syncs Sonarr series and episodes including shared multi-episode files and skips disabled connections', function () {
    Queue::fake();

    $sonarr = ArrConnection::factory()->sonarr()->create(['url' => 'http://sonarr:8989', 'api_version' => 'v5']);
    ArrConnection::factory()->create(['enabled' => false]);

    Saloon::fake([
        GetSeries::class => MockResponse::make([
            [
                'id' => 10,
                'title' => 'Severance',
                'sortTitle' => 'severance',
                'year' => 2022,
                'network' => 'Apple TV+',
                'status' => 'continuing',
                'seriesType' => 'standard',
                'overview' => 'Work-life balance.',
                'tvdbId' => 371980,
                'imdbId' => 'tt11280740',
                'titleSlug' => 'severance',
                'path' => '/tv/Severance',
                'rootFolderPath' => '/tv',
                'monitored' => true,
                'added' => '2026-01-10T10:00:00Z',
                'images' => [['coverType' => 'poster', 'remoteUrl' => 'https://artworks.thetvdb.com/severance.jpg']],
            ],
        ]),
        GetEpisodeFiles::class => MockResponse::make([
            [
                'id' => 501,
                'seriesId' => 10,
                'seasonNumber' => 1,
                'path' => '/tv/Severance/Season 01/Severance - S01E01E02.mkv',
                'size' => 3_000_000_000,
                'quality' => ['quality' => ['name' => 'WEBDL-1080p']],
            ],
        ]),
        GetEpisodes::class => MockResponse::make([
            [
                'id' => 1001,
                'seriesId' => 10,
                'episodeFileId' => 501,
                'seasonNumber' => 1,
                'episodeNumber' => 1,
                'title' => 'Good News About Hell',
                'airDateUtc' => '2022-02-18T00:00:00Z',
                'hasFile' => true,
                'monitored' => true,
            ],
            [
                'id' => 1002,
                'seriesId' => 10,
                'episodeFileId' => 501,
                'seasonNumber' => 1,
                'episodeNumber' => 2,
                'title' => 'Half Loop',
                'airDateUtc' => '2022-02-18T00:00:00Z',
                'hasFile' => true,
                'monitored' => true,
            ],
            [
                'id' => 1003,
                'seriesId' => 10,
                'episodeFileId' => 0,
                'seasonNumber' => 1,
                'episodeNumber' => 3,
                'title' => 'In Perpetuity',
                'airDateUtc' => '2022-02-25T00:00:00Z',
                'hasFile' => false,
                'monitored' => true,
            ],
        ]),
    ]);

    $summary = app(SyncArrLibrary::class)->handle();

    expect($summary['connections'])->toBe(1)
        ->and($summary['series'])->toBe(1)
        ->and($summary['episodes'])->toBe(3)
        ->and($summary['queued_for_analysis'])->toBe(1);

    $series = Series::query()->sole();
    $file = MediaFile::query()->sole();
    $episodes = Episode::query()->orderBy('episode_number')->get();

    expect($series->title)->toBe('Severance')
        ->and($series->poster_url)->toBe('https://artworks.thetvdb.com/severance.jpg')
        ->and($episodes[0]->media_file_id)->toBe($file->id)
        ->and($episodes[1]->media_file_id)->toBe($file->id)
        ->and($episodes[2]->media_file_id)->toBeNull()
        ->and($file->path)->toBe('/tv/Severance/Season 01/Severance - S01E01E02.mkv');

    Saloon::assertSent(fn (GetSeries $request): bool => $request->resolveEndpoint() === '/api/v5/series');
    Saloon::assertSent(fn (GetEpisodeFiles $request): bool => $request->resolveEndpoint() === '/api/v5/episodefile' && $request->query()->get('seriesId') === 10);
    Saloon::assertSent(fn (GetEpisodes $request): bool => $request->resolveEndpoint() === '/api/v5/episode' && $request->query()->get('seriesId') === 10);
    Queue::assertPushed(AnalyseLibraryFileJob::class, 1);

    $series->update(['managed' => false]);
    $file->update(['status' => MediaFileStatus::MatchesProfile, 'analysed_at' => now()]);

    Queue::fake();
    Saloon::fake([
        GetSeries::class => MockResponse::make([]),
    ]);

    app(SyncArrLibrary::class)->syncConnection($sonarr);

    expect(Series::query()->count())->toBe(0)
        ->and(Episode::query()->count())->toBe(0)
        ->and(MediaFile::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('runs library sync as a scheduled task', function () {
    Queue::fake();
    ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_version' => 'v3']);

    Saloon::fake([
        GetMovies::class => MockResponse::make([
            radarrMoviePayload(1, 'Arrival', [
                'id' => 11,
                'path' => '/movies/Arrival/Arrival.mkv',
                'size' => 1_000_000,
                'quality' => ['quality' => ['name' => 'Bluray-1080p']],
            ]),
        ]),
    ]);

    $this->artisan('cidarr:run-task sync_library --scheduled')
        ->assertSuccessful();

    $run = TaskRun::query()->sole();

    expect($run->task)->toBe(ScheduledTask::SyncLibrary)
        ->and($run->status)->toBe('completed')
        ->and(Movie::query()->count())->toBe(1);
});

test('records syncing_at during sync and clears it while recording last_synced_at even on errors', function () {
    Queue::fake();
    $radarr = ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_version' => 'v3']);
    $seenSyncing = false;

    Saloon::fake([
        GetMovies::class => function () use ($radarr, &$seenSyncing): MockResponse {
            $seenSyncing = $radarr->fresh()?->syncing_at !== null;

            return MockResponse::make([]);
        },
    ]);

    app()->call([new SyncArrLibraryJob($radarr->id), 'handle']);
    $radarr->refresh();

    expect($seenSyncing)->toBeTrue()
        ->and($radarr->syncing_at)->toBeNull()
        ->and($radarr->last_synced_at)->not->toBeNull();

    Saloon::fake([
        GetMovies::class => MockResponse::make(status: 500),
    ]);

    expect(fn () => app()->call([new SyncArrLibraryJob($radarr->id), 'handle']))->toThrow(RequestException::class);
    expect($radarr->fresh()?->syncing_at)->toBeNull();
});

test('shares live library sync and analysis progress through Inertia', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('librarySync', [
                'active' => false,
                'syncing' => [],
                'pendingFiles' => 0,
                'totalFiles' => 0,
                'currentFile' => null,
            ]),
        );

    $radarr = ArrConnection::factory()->create(['name' => 'Radarr 4K', 'syncing_at' => now()]);
    MediaFile::factory()->create([
        'arr_connection_id' => $radarr->id,
        'path' => '/media/movies/The Dark Knight.mkv',
        'status' => MediaFileStatus::Pending,
    ]);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('librarySync', [
                'active' => true,
                'syncing' => ['Radarr 4K'],
                'pendingFiles' => 1,
                'totalFiles' => 1,
                'currentFile' => 'The Dark Knight.mkv',
            ]),
        );

    MediaFile::factory()->create(['arr_connection_id' => $radarr->id, 'status' => MediaFileStatus::Pending]);
    MediaFile::factory()->count(3)->matchesProfile()->create(['arr_connection_id' => $radarr->id]);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('librarySync', [
                'active' => true,
                'syncing' => ['Radarr 4K'],
                'pendingFiles' => 2,
                'totalFiles' => 5,
                'currentFile' => null,
            ]),
        );
});

<?php

use App\Actions\EnsureApiKey;
use App\Actions\ResolveMediaProfile;
use App\Data\MediaManagementSettings;
use App\Enums\ConversionStatus;
use App\Jobs\SyncArrLibraryJob;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
    $this->apiKey = app(EnsureApiKey::class)->handle();
});

test('rejects webhook requests without a valid API key before revealing connections', function (?string $key) {
    $headers = $key === null ? [] : ['X-Api-Key' => $key];

    $this->postJson('/api/v1/webhook/9999', ['eventType' => 'Test'], $headers)
        ->assertUnauthorized();
})->with([
    'missing' => [null],
    'wrong' => ['not-the-key'],
]);

test('accepts the API key in the X-Api-Key header or apikey query parameter', function () {
    $connection = ArrConnection::factory()->create();

    $this->postJson(route('api.v1.webhook', $connection), ['eventType' => 'Test'], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Test', 'status' => 'ok']);

    $this->postJson(route('api.v1.webhook', ['arrConnection' => $connection, 'apikey' => $this->apiKey]), ['eventType' => 'Test'])
        ->assertOk()
        ->assertJson(['event' => 'Test', 'status' => 'ok']);
});

test('queues a Radarr download and stores the connection and movie ID', function () {
    $connection = ArrConnection::factory()->create();
    Storage::put('movies/Arrival (2016)/Arrival (2016).mkv', 'video');
    $path = Storage::path('movies/Arrival (2016)/Arrival (2016).mkv');

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'isUpgrade' => true,
        'movie' => [
            'id' => 42,
            'title' => 'Arrival',
            'folderPath' => Storage::path('movies/Arrival (2016)'),
        ],
        'movieFile' => [
            'id' => 101,
            'relativePath' => 'Arrival (2016).mkv',
            'path' => $path,
        ],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Download', 'status' => 'ok', 'queued' => 1]);

    $conversion = Conversion::query()->sole();

    expect($conversion->path)->toBe($path)
        ->and($conversion->status)->toBe(ConversionStatus::Queued)
        ->and($conversion->is_import)->toBeTrue()
        ->and($conversion->arr_connection_id)->toBe($connection->id)
        ->and($conversion->arr_entity_id)->toBe(42);
});

test('falls back to folderPath and relativePath when path is omitted', function () {
    $connection = ArrConnection::factory()->create();
    Storage::put('movies/Dune/Dune.mkv', 'video');

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'movie' => ['id' => 7, 'folderPath' => Storage::path('movies/Dune')],
        'movieFile' => ['relativePath' => 'Dune.mkv'],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['queued' => 1]);

    expect(Conversion::query()->sole()->path)->toBe(Storage::path('movies/Dune/Dune.mkv'));
});

test('queues single and multi-episode Sonarr downloads with the series ID', function () {
    $connection = ArrConnection::factory()->sonarr()->create();
    Storage::put('tv/Show/S01/E01.mkv', 'video');
    Storage::put('tv/Show/S01/E02.mkv', 'video');

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'series' => ['id' => 12, 'path' => Storage::path('tv/Show')],
        'episodeFiles' => [
            ['path' => Storage::path('tv/Show/S01/E01.mkv')],
            ['relativePath' => 'S01/E02.mkv'],
        ],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['queued' => 2]);

    $conversions = Conversion::query()->orderBy('id')->get();

    expect($conversions)->toHaveCount(2)
        ->and($conversions->pluck('path')->all())->toBe([
            Storage::path('tv/Show/S01/E01.mkv'),
            Storage::path('tv/Show/S01/E02.mkv'),
        ])
        ->and($conversions->every(fn (Conversion $conversion): bool => $conversion->arr_connection_id === $connection->id && $conversion->arr_entity_id === 12))->toBeTrue();
});

test('records a failed conversion in History when the downloaded file does not exist inside Cidarr', function () {
    $connection = ArrConnection::factory()->create(['name' => 'Radarr 4K']);

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'movie' => ['id' => 9, 'folderPath' => '/missing'],
        'movieFile' => ['path' => '/missing/movie.mkv'],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Download', 'status' => 'ok', 'queued' => 0, 'failed' => 1]);

    $conversion = Conversion::query()->sole();

    expect($conversion->status)->toBe(ConversionStatus::Failed)
        ->and($conversion->path)->toBe('/missing/movie.mkv')
        ->and($conversion->arr_path)->toBe('/missing/movie.mkv')
        ->and($conversion->arr_connection_id)->toBe($connection->id)
        ->and($conversion->arr_entity_id)->toBe(9)
        ->and($conversion->error)->toContain('/missing/movie.mkv', 'Remote Path Mapping');
});

test('names the mapped path when a remote path mapping leads to a file that does not exist', function () {
    $connection = ArrConnection::factory()->create(['name' => 'Radarr']);
    ArrPathMapping::factory()->create(['arr_connection_id' => $connection->id, 'remote_path' => '/movies', 'local_path' => '/data/movies']);

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'movie' => ['id' => 9, 'folderPath' => '/movies/Arrival'],
        'movieFile' => ['path' => '/movies/Arrival/Arrival.mkv'],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['failed' => 1]);

    expect(Conversion::query()->sole()->error)->toContain('/movies/Arrival/Arrival.mkv', '/data/movies/Arrival/Arrival.mkv');
});

test('ignores non-test webhooks for a disabled connection', function () {
    $connection = ArrConnection::factory()->create(['enabled' => false]);
    Storage::put('movies/Movie.mkv', 'video');

    $this->postJson(route('api.v1.webhook', $connection), ['eventType' => 'Test'], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'movie' => ['id' => 5],
        'movieFile' => ['path' => Storage::path('movies/Movie.mkv')],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['status' => 'ignored', 'reason' => 'connection disabled']);

    expect(Conversion::query()->count())->toBe(0);
});

test('updates queued conversion paths on Rename without touching active or done ones', function () {
    $radarr = ArrConnection::factory()->create();
    $sonarr = ArrConnection::factory()->sonarr()->create();

    $queuedMovie = Conversion::factory()->create(['path' => '/movies/Old.mkv']);
    $convertingMovie = Conversion::factory()->converting()->create(['path' => '/movies/Running.mkv']);
    $queuedEpisode = Conversion::factory()->create(['path' => '/tv/Show/S01E01.old.mkv']);

    $this->postJson(route('api.v1.webhook', $radarr), [
        'eventType' => 'Rename',
        'movie' => ['id' => 1, 'folderPath' => '/movies'],
        'renamedMovieFiles' => [
            ['previousPath' => '/movies/Old.mkv', 'path' => '/movies/New.mkv'],
            ['previousPath' => '/movies/Running.mkv', 'path' => '/movies/Running.new.mkv'],
        ],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Rename', 'status' => 'ok', 'updated' => 1]);

    $this->postJson(route('api.v1.webhook', $sonarr), [
        'eventType' => 'Rename',
        'series' => ['id' => 2, 'path' => '/tv/Show'],
        'renamedEpisodeFiles' => [
            ['previousRelativePath' => 'S01E01.old.mkv', 'relativePath' => 'S01E01.new.mkv'],
        ],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Rename', 'status' => 'ok', 'updated' => 1]);

    expect($queuedMovie->fresh()?->path)->toBe('/movies/New.mkv')
        ->and($convertingMovie->fresh()?->path)->toBe('/movies/Running.mkv')
        ->and($queuedEpisode->fresh()?->path)->toBe('/tv/Show/S01E01.new.mkv');
});

test('cancels queued or running conversions when the arr deletes the file', function () {
    $radarr = ArrConnection::factory()->create();
    $sonarr = ArrConnection::factory()->sonarr()->create();

    $queued = Conversion::factory()->create(['path' => '/movies/Deleted.mkv']);
    $converting = Conversion::factory()->converting()->create(['path' => '/tv/Show/Deleted.mkv']);

    $this->postJson(route('api.v1.webhook', $radarr), [
        'eventType' => 'MovieFileDelete',
        'movie' => ['id' => 1],
        'movieFile' => ['path' => '/movies/Deleted.mkv'],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'MovieFileDelete', 'status' => 'ok', 'cancelled' => 1]);

    $this->postJson(route('api.v1.webhook', $sonarr), [
        'eventType' => 'EpisodeFileDelete',
        'series' => ['id' => 2],
        'episodeFile' => ['path' => '/tv/Show/Deleted.mkv'],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'EpisodeFileDelete', 'status' => 'ok', 'cancelled' => 1]);

    expect($queued->fresh()?->status)->toBe(ConversionStatus::Cancelled)
        ->and($converting->fresh()?->cancel_requested)->toBeTrue();
});

test('cancels old queued files included in deletedFiles on an upgrade', function () {
    $connection = ArrConnection::factory()->create();
    $old = Conversion::factory()->create(['path' => Storage::path('movies/Arrival/Arrival 720p.mkv')]);
    Storage::put('movies/Arrival/Arrival 1080p.mkv', 'video');

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'isUpgrade' => true,
        'movie' => ['id' => 42, 'folderPath' => Storage::path('movies/Arrival')],
        'movieFile' => ['path' => Storage::path('movies/Arrival/Arrival 1080p.mkv')],
        'deletedFiles' => [
            ['path' => Storage::path('movies/Arrival/Arrival 720p.mkv')],
        ],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['queued' => 1]);

    expect($old->fresh()?->status)->toBe(ConversionStatus::Cancelled)
        ->and(Conversion::query()->where('status', ConversionStatus::Queued)->sole()->path)
        ->toBe(Storage::path('movies/Arrival/Arrival 1080p.mkv'));
});

test('acknowledges and ignores unhandled event types', function () {
    $connection = ArrConnection::factory()->create();

    $this->postJson(route('api.v1.webhook', $connection), ['eventType' => 'Grab'], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Grab', 'status' => 'ignored']);
});

test('applies remote path mappings on download, rename and delete webhooks', function () {
    Storage::put('data/movies/Arrival (2016)/Arrival.mkv', 'video');

    $connection = ArrConnection::factory()->create();
    ArrPathMapping::factory()->create([
        'arr_connection_id' => $connection->id,
        'remote_path' => '/movies',
        'local_path' => Storage::path('data/movies'),
    ]);

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'movie' => ['id' => 42, 'folderPath' => '/movies/Arrival (2016)'],
        'movieFile' => ['path' => '/movies/Arrival (2016)/Arrival.mkv'],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['queued' => 1]);

    $conversion = Conversion::query()->sole();
    expect($conversion->path)->toBe(Storage::path('data/movies/Arrival (2016)/Arrival.mkv'));

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Rename',
        'movie' => ['id' => 42, 'folderPath' => '/movies/Arrival (2016)'],
        'renamedMovieFiles' => [
            [
                'previousPath' => '/movies/Arrival (2016)/Arrival.mkv',
                'path' => '/movies/Arrival (2016)/Arrival (2016).mkv',
            ],
        ],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['updated' => 1]);

    expect($conversion->fresh()?->path)->toBe(Storage::path('data/movies/Arrival (2016)/Arrival (2016).mkv'));

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'MovieFileDelete',
        'movie' => ['id' => 42, 'folderPath' => '/movies/Arrival (2016)'],
        'movieFile' => ['path' => '/movies/Arrival (2016)/Arrival (2016).mkv'],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['cancelled' => 1]);

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Cancelled);
});

test('keeps library media files in sync on download, rename, and delete webhooks', function () {
    Storage::put('movies/Dune/Dune.mkv', 'video');
    $connection = ArrConnection::factory()->create();
    $file = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $connection->id,
        'arr_path' => Storage::path('movies/Dune/Dune.mkv'),
        'path' => Storage::path('movies/Dune/Dune.mkv'),
    ]);
    $movie = Movie::factory()->create([
        'arr_connection_id' => $connection->id,
        'arr_id' => 42,
        'media_file_id' => $file->id,
    ]);

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'movie' => ['id' => 42, 'folderPath' => Storage::path('movies/Dune')],
        'movieFile' => ['path' => Storage::path('movies/Dune/Dune.mkv')],
    ], ['X-Api-Key' => $this->apiKey])->assertOk();

    expect(Conversion::query()->sole()->media_file_id)->toBe($file->id);

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Rename',
        'movie' => ['id' => 42, 'folderPath' => Storage::path('movies/Dune')],
        'renamedMovieFiles' => [
            [
                'previousPath' => Storage::path('movies/Dune/Dune.mkv'),
                'path' => Storage::path('movies/Dune/Dune (2021).mkv'),
            ],
        ],
    ], ['X-Api-Key' => $this->apiKey])->assertOk();

    expect($file->fresh()?->path)->toBe(Storage::path('movies/Dune/Dune (2021).mkv'))
        ->and($file->fresh()?->arr_path)->toBe(Storage::path('movies/Dune/Dune (2021).mkv'));

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'MovieFileDelete',
        'movie' => ['id' => 42, 'folderPath' => Storage::path('movies/Dune')],
        'movieFile' => ['path' => Storage::path('movies/Dune/Dune (2021).mkv')],
    ], ['X-Api-Key' => $this->apiKey])->assertOk();

    expect(MediaFile::query()->find($file->id))->toBeNull()
        ->and($movie->fresh()?->media_file_id)->toBeNull();
});

test('ignores download webhooks for unmanaged movies, series, and episodes', function () {
    Storage::put('movies/Dune/Dune.mkv', 'video');
    Storage::put('tv/Show/S01E01.mkv', 'video');
    Storage::put('tv/ManagedShow/S01E02.mkv', 'video');

    $radarr = ArrConnection::factory()->create();
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 42,
        'managed' => false,
    ]);

    $sonarr = ArrConnection::factory()->sonarr()->create();
    Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_id' => 77,
        'managed' => false,
    ]);
    $managedSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_id' => 88,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $managedSeries->id,
        'arr_id' => 502,
        'managed' => false,
    ]);

    $this->postJson(route('api.v1.webhook', $radarr), [
        'eventType' => 'Download',
        'movie' => ['id' => 42, 'folderPath' => Storage::path('movies/Dune')],
        'movieFile' => ['path' => Storage::path('movies/Dune/Dune.mkv')],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Download', 'status' => 'ignored', 'reason' => 'unmanaged']);

    $this->postJson(route('api.v1.webhook', $sonarr), [
        'eventType' => 'Download',
        'series' => ['id' => 77, 'path' => Storage::path('tv/Show')],
        'episodeFile' => ['path' => Storage::path('tv/Show/S01E01.mkv')],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Download', 'status' => 'ignored', 'reason' => 'unmanaged']);

    $this->postJson(route('api.v1.webhook', $sonarr), [
        'eventType' => 'Download',
        'series' => ['id' => 88, 'path' => Storage::path('tv/ManagedShow')],
        'episodes' => [['id' => 502]],
        'episodeFile' => ['path' => Storage::path('tv/ManagedShow/S01E02.mkv')],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson(['event' => 'Download', 'status' => 'ignored', 'reason' => 'unmanaged']);

    expect(Conversion::query()->count())->toBe(0);
});

test('a new download follows the profile of its movie instead of the default profile', function () {
    Queue::fake();
    $profile = Profile::query()->where('is_default', false)->firstOrFail();
    $connection = ArrConnection::factory()->create();
    Movie::factory()->create(['arr_connection_id' => $connection->id, 'arr_id' => 42, 'profile_id' => $profile->id]);
    Storage::put('movies/Arrival/Arrival.mkv', 'video');

    $this->postJson(route('api.v1.webhook', $connection), [
        'eventType' => 'Download',
        'movie' => ['id' => 42],
        'movieFile' => ['id' => 101, 'path' => Storage::path('movies/Arrival/Arrival.mkv')],
    ], ['X-Api-Key' => $this->apiKey])->assertOk();

    $mediaFile = MediaFile::query()->findOrFail(Conversion::query()->sole()->media_file_id);

    expect(app(ResolveMediaProfile::class)->forMediaFile($mediaFile)->profile?->id)->toBe($profile->id);
});

test('syncs without auto-converting on download webhooks when require approval mode is enabled', function () {
    Queue::fake();
    Storage::put('movies/Arrival/Arrival.mkv', 'video');

    (new MediaManagementSettings(
        recycleBin: false,
        recycleBinCleanupDays: 7,
        skipFreeSpaceCheck: false,
        minimumFreeSpaceMb: 100,
        requireApproval: true,
    ))->save();

    $radarr = ArrConnection::factory()->create();

    $this->postJson(route('api.v1.webhook', $radarr), [
        'eventType' => 'Download',
        'movie' => ['id' => 99, 'folderPath' => Storage::path('movies/Arrival')],
        'movieFile' => ['path' => Storage::path('movies/Arrival/Arrival.mkv')],
    ], ['X-Api-Key' => $this->apiKey])
        ->assertOk()
        ->assertJson([
            'event' => 'Download',
            'status' => 'ok',
            'queued' => 0,
            'approval_required' => true,
        ]);

    expect(Conversion::query()->count())->toBe(0);
    Queue::assertPushed(SyncArrLibraryJob::class, fn (SyncArrLibraryJob $job): bool => $job->arrConnectionId === $radarr->id);
});

test('handles MovieAdded, MovieDelete, SeriesAdd, and SeriesDelete lifecycle webhooks', function () {
    Queue::fake();

    $radarr = ArrConnection::factory()->create();
    $sonarr = ArrConnection::factory()->sonarr()->create();

    $movieFile = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $radarr->id]);
    $movie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 50,
        'media_file_id' => $movieFile->id,
    ]);

    $series = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_id' => 60,
    ]);
    $episodeFile = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $sonarr->id]);
    Episode::factory()->create([
        'series_id' => $series->id,
        'media_file_id' => $episodeFile->id,
    ]);

    $this->postJson(route('api.v1.webhook', $radarr), [
        'eventType' => 'MovieAdded',
        'movie' => ['id' => 51],
    ], ['X-Api-Key' => $this->apiKey])->assertOk();

    $this->postJson(route('api.v1.webhook', $sonarr), [
        'eventType' => 'SeriesAdd',
        'series' => ['id' => 61],
    ], ['X-Api-Key' => $this->apiKey])->assertOk();

    Queue::assertPushed(SyncArrLibraryJob::class, 2);

    $this->postJson(route('api.v1.webhook', $radarr), [
        'eventType' => 'MovieDelete',
        'movie' => ['id' => 50],
    ], ['X-Api-Key' => $this->apiKey])->assertOk();

    expect(Movie::query()->whereKey($movie->id)->exists())->toBeFalse()
        ->and(MediaFile::query()->whereKey($movieFile->id)->exists())->toBeFalse();

    $this->postJson(route('api.v1.webhook', $sonarr), [
        'eventType' => 'SeriesDelete',
        'series' => ['id' => 60],
    ], ['X-Api-Key' => $this->apiKey])->assertOk();

    expect(Series::query()->whereKey($series->id)->exists())->toBeFalse()
        ->and(MediaFile::query()->whereKey($episodeFile->id)->exists())->toBeFalse();
});

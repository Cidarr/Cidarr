<?php

use App\Enums\ConversionStatus;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('lists only managed movies and episodes needing work, deduplicates multi-episode files, filters, and builds dry-run breakdown', function () {
    $radarr = ArrConnection::factory()->create(['name' => 'Radarr']);
    $sonarr = ArrConnection::factory()->sonarr()->create(['name' => 'Sonarr']);

    $videoFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'size' => 8_000_000_000,
        'media_info' => ['container' => 'matroska', 'duration' => 7200.0],
        'checks' => [
            ['area' => 'video', 'label' => 'Video codec', 'passed' => false, 'detail' => 'The video is HEVC; it needs to be H.264.'],
        ],
        'planned_steps' => [
            'Encode video #0 to H.264 1920×1080 at CRF 22, peaks at most 10,000 kb/s.',
            'Copy audio #1 as it is.',
        ],
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $videoFile->id,
        'title' => 'Dune',
        'sort_title' => 'dune',
        'managed' => true,
    ]);

    $metadataFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'size' => 2_000_000_000,
        'media_info' => ['container' => 'mov,mp4,m4a,3gp,3g2,mj2', 'duration' => 6000.0],
        'checks' => [
            ['area' => 'video', 'label' => 'H.264 level', 'passed' => false, 'detail' => 'Level is 5.1; needs 4.1 or lower.'],
        ],
        'planned_steps' => [
            'Copy video #0 (h264 1920×1080) and rewrite H.264 level from 5.1 to 4.1.',
            'Copy audio #1 as it is.',
        ],
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $metadataFile->id,
        'title' => 'Arrival',
        'sort_title' => 'arrival',
        'managed' => true,
    ]);

    $unmanagedMovieFile = MediaFile::factory()->needsWork()->create(['arr_connection_id' => $radarr->id]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $unmanagedMovieFile->id,
        'title' => 'Unmanaged Movie',
        'managed' => false,
    ]);

    $directMovieFile = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $radarr->id]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $directMovieFile->id,
        'title' => 'Already Good',
        'managed' => true,
    ]);

    $managedSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Andor',
        'managed' => true,
    ]);
    $audioSharedFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'size' => 3_000_000_000,
        'media_info' => ['container' => 'matroska', 'duration' => 3600.0],
        'checks' => [
            ['area' => 'audio', 'label' => 'Audio codec', 'passed' => false, 'detail' => 'DTS audio needs AAC.'],
        ],
        'planned_steps' => [
            'Copy video #0 (h264 1920×1080) as it is.',
            'Make an AAC stereo track in English from audio #1 (dts 5.1), the default track.',
        ],
    ]);
    Episode::factory()->create([
        'series_id' => $managedSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'Kassa',
        'media_file_id' => $audioSharedFile->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $managedSeries->id,
        'season_number' => 1,
        'episode_number' => 2,
        'title' => 'That Would Be Me',
        'media_file_id' => $audioSharedFile->id,
        'managed' => true,
    ]);

    $remuxFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'size' => 1_500_000_000,
        'media_info' => ['container' => 'matroska', 'duration' => 2700.0],
        'checks' => [
            ['area' => 'container', 'label' => 'Container', 'passed' => false, 'detail' => 'Container is MKV; needs MP4.'],
        ],
        'planned_steps' => [
            'Copy video #0 (h264 1920×1080) as it is.',
            'Copy audio #1 as it is.',
        ],
    ]);
    Episode::factory()->create([
        'series_id' => $managedSeries->id,
        'season_number' => 1,
        'episode_number' => 3,
        'title' => 'Reckoning',
        'media_file_id' => $remuxFile->id,
        'managed' => true,
    ]);

    $unmanagedEpisodeFile = MediaFile::factory()->needsWork()->create(['arr_connection_id' => $sonarr->id]);
    Episode::factory()->create([
        'series_id' => $managedSeries->id,
        'season_number' => 1,
        'episode_number' => 4,
        'media_file_id' => $unmanagedEpisodeFile->id,
        'managed' => false,
    ]);

    $unmanagedSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Dark',
        'managed' => false,
    ]);
    $unmanagedSeriesFile = MediaFile::factory()->needsWork()->create(['arr_connection_id' => $sonarr->id]);
    Episode::factory()->create([
        'series_id' => $unmanagedSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $unmanagedSeriesFile->id,
        'managed' => true,
    ]);

    $this->get(route('wanted.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('wanted/Index')
            ->where('needsWorkCount', 4)
            ->has('items.data', 4)
            ->where('dryRun.totalFiles', 4)
            ->where('dryRun.totalSize', 14_500_000_000)
            ->where('dryRun.categories.metadata.count', 1)
            ->where('dryRun.categories.remux.count', 1)
            ->where('dryRun.categories.audio.count', 1)
            ->where('dryRun.categories.video.count', 1)
            ->where('dryRun.estimatedSeconds', null),
        );

    $now = now();
    Conversion::factory()->create([
        'status' => ConversionStatus::Done,
        'steps' => ['Encode video #0 to H.264 1920×1080 at CRF 22.'],
        'duration' => 1000.0,
        'started_at' => $now->copy()->subSeconds(500),
        'finished_at' => $now,
    ]);
    Conversion::factory()->create([
        'status' => ConversionStatus::Done,
        'steps' => ['Copy video #0 as it is.', 'Make an AAC stereo track in English from audio #1.'],
        'duration' => 1000.0,
        'started_at' => $now->copy()->subSeconds(100),
        'finished_at' => $now,
    ]);
    Conversion::factory()->create([
        'status' => ConversionStatus::Done,
        'steps' => ['Copy video #0 as it is.', 'Copy audio #1 as it is.'],
        'duration' => 1000.0,
        'started_at' => $now->copy()->subSeconds(10),
        'finished_at' => $now,
    ]);

    $this->get(route('wanted.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('dryRun.categories.video.estimatedSeconds', 3600)
            ->where('dryRun.categories.audio.estimatedSeconds', 360)
            ->where('dryRun.categories.remux.estimatedSeconds', 27)
            ->where('dryRun.categories.metadata.estimatedSeconds', 60)
            ->where('dryRun.estimatedSeconds', 4047),
        );

    $this->get(route('wanted.index', ['type' => 'movies']))
        ->assertInertia(fn (Assert $page) => $page->has('items.data', 2));

    $this->get(route('wanted.index', ['type' => 'series']))
        ->assertInertia(fn (Assert $page) => $page->has('items.data', 2));

    $this->get(route('wanted.index', ['work' => 'video']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.title', 'Dune'),
        );

    $this->get(route('wanted.index', ['search' => 'kassa']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.workType', 'audio'),
        );
});

test('queues selected or all files needing work and unmanages movie or episode items', function () {
    Storage::fake();
    Storage::put('movies/Dune.mkv', 'video-1');
    Storage::put('tv/Andor.S01E01.mkv', 'video-2');

    $radarr = ArrConnection::factory()->create();
    $sonarr = ArrConnection::factory()->sonarr()->create();

    $movieFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => Storage::path('movies/Dune.mkv'),
        'path' => Storage::path('movies/Dune.mkv'),
    ]);
    $movie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 11,
        'media_file_id' => $movieFile->id,
        'managed' => true,
    ]);

    $episodeFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_path' => Storage::path('tv/Andor.S01E01.mkv'),
        'path' => Storage::path('tv/Andor.S01E01.mkv'),
    ]);
    $series = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_id' => 22,
        'managed' => true,
    ]);
    $episode = Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $episodeFile->id,
        'managed' => true,
    ]);

    $this->post(route('wanted.convert'), ['ids' => [$movieFile->id]])
        ->assertRedirect();

    $conversion = Conversion::query()->sole();
    expect($conversion->media_file_id)->toBe($movieFile->id)
        ->and($conversion->arr_entity_id)->toBe(11)
        ->and($conversion->status)->toBe(ConversionStatus::Queued);

    $this->post(route('wanted.convert'), ['all' => true])
        ->assertRedirect();

    expect(Conversion::query()->count())->toBe(2);

    $this->patch(route('wanted.unmanage', $movieFile))->assertRedirect();
    expect($movie->fresh()?->managed)->toBeFalse();

    $this->patch(route('wanted.unmanage', $episodeFile))->assertRedirect();
    expect($episode->fresh()?->managed)->toBeFalse()
        ->and($series->fresh()?->managed)->toBeTrue();

    $this->get(route('wanted.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('needsWorkCount', 0)
            ->has('items.data', 0),
        );
});

test('exposes empty-state flags for arr connections, pending files, and analysed managed counts', function () {
    $this->get(route('wanted.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('hasArrConnections', false)
            ->where('analysedManagedCount', 0)
            ->where('pendingCount', 0)
            ->where('queuedCount', 0),
        );

    $radarr = ArrConnection::factory()->create();
    $pendingFile = MediaFile::factory()->create([
        'arr_connection_id' => $radarr->id,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $pendingFile->id,
        'managed' => true,
    ]);

    $this->get(route('wanted.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('hasArrConnections', true)
            ->where('analysedManagedCount', 0)
            ->where('pendingCount', 1)
            ->where('queuedCount', 0),
        );

    $directFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $radarr->id,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $directFile->id,
        'managed' => true,
    ]);

    $this->get(route('wanted.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('hasArrConnections', true)
            ->where('analysedManagedCount', 1)
            ->where('pendingCount', 1)
            ->where('queuedCount', 0),
        );
});

test('excludes already-queued files from queueable counts and supports filtered bulk convert', function () {
    Storage::fake();
    Storage::put('movies/Remux.mkv', 'remux-video');
    Storage::put('movies/Encode.mkv', 'encode-video');
    Storage::put('movies/Queued.mkv', 'queued-video');

    $radarr = ArrConnection::factory()->create();

    $remuxFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => Storage::path('movies/Remux.mkv'),
        'path' => Storage::path('movies/Remux.mkv'),
        'media_info' => ['container' => 'matroska', 'duration' => 3600.0],
        'planned_steps' => [
            'Copy video #0 (h264 1920×1080) as it is.',
            'Copy audio #1 as it is.',
        ],
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 301,
        'media_file_id' => $remuxFile->id,
        'title' => 'Remux Movie',
        'managed' => true,
    ]);

    $encodeFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => Storage::path('movies/Encode.mkv'),
        'path' => Storage::path('movies/Encode.mkv'),
        'media_info' => ['container' => 'matroska', 'duration' => 3600.0],
        'planned_steps' => [
            'Encode video #0 to H.264 1920×1080 at CRF 22.',
        ],
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 302,
        'media_file_id' => $encodeFile->id,
        'title' => 'Encode Movie',
        'managed' => true,
    ]);

    $alreadyQueuedFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => Storage::path('movies/Queued.mkv'),
        'path' => Storage::path('movies/Queued.mkv'),
        'media_info' => ['container' => 'matroska', 'duration' => 3600.0],
        'planned_steps' => [
            'Copy video #0 (h264 1920×1080) as it is.',
            'Copy audio #1 as it is.',
        ],
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 303,
        'media_file_id' => $alreadyQueuedFile->id,
        'title' => 'Already Queued Movie',
        'managed' => true,
    ]);
    Conversion::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $alreadyQueuedFile->id,
        'path' => $alreadyQueuedFile->path,
        'status' => ConversionStatus::Queued,
    ]);

    $this->get(route('wanted.index', ['work' => 'remux']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('needsWorkCount', 2)
            ->where('queuedCount', 1)
            ->where('dryRun.totalFiles', 2)
            ->where('filteredDryRun.totalFiles', 1)
            ->has('items.data', 2),
        );

    $this->post(route('wanted.convert'), [
        'filtered' => true,
        'work' => 'remux',
        'type' => 'all',
        'search' => '',
    ])->assertRedirect();

    $queuedIds = Conversion::query()->pluck('media_file_id')->all();
    expect($queuedIds)->toContain($remuxFile->id)
        ->and($queuedIds)->toContain($alreadyQueuedFile->id)
        ->and($queuedIds)->not->toContain($encodeFile->id);
});

test('reads page size from cookie and clamps out-of-range page for wanted', function () {
    $radarr = ArrConnection::factory()->create();

    foreach (range(1, 7) as $index) {
        $file = MediaFile::factory()->needsWork()->create([
            'arr_connection_id' => $radarr->id,
            'planned_steps' => ['Encode video #0 to H.264 1920×1080.'],
        ]);

        Movie::factory()->create([
            'arr_connection_id' => $radarr->id,
            'media_file_id' => $file->id,
            'title' => "Movie {$index}",
            'sort_title' => "movie {$index}",
            'managed' => true,
        ]);
    }

    $this->withUnencryptedCookie('cidarr_page_size_wanted', '5')
        ->get(route('wanted.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 5)
            ->where('items.currentPage', 1)
            ->where('items.lastPage', 2)
            ->has('items.data', 5),
        );

    $this->withUnencryptedCookie('cidarr_page_size_wanted', '5')
        ->get(route('wanted.index', ['page' => 9]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('items.currentPage', 2)
            ->where('items.lastPage', 2)
            ->where('items.total', 7)
            ->has('items.data', 2),
        );
});

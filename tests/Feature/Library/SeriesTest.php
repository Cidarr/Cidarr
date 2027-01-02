<?php

use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Jobs\AnalyseLibraryFileJob;
use App\Jobs\SyncArrLibraryJob;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('lists, filters, searches, and sorts series with deduplicated file stats and summary counts', function () {
    $sonarr = ArrConnection::factory()->sonarr()->create(['name' => 'Sonarr']);

    $directSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Andor',
        'sort_title' => 'andor',
        'year' => 2022,
        'managed' => true,
    ]);
    $sharedFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $sonarr->id,
        'size' => 2_000_000_000,
    ]);
    Episode::factory()->create([
        'series_id' => $directSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $sharedFile->id,
    ]);
    Episode::factory()->create([
        'series_id' => $directSeries->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => $sharedFile->id,
    ]);

    $needsWorkSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Severance',
        'sort_title' => 'severance',
        'year' => 2022,
        'managed' => true,
    ]);
    $needsWorkFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'size' => 5_000_000_000,
    ]);
    Episode::factory()->create([
        'series_id' => $needsWorkSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $needsWorkFile->id,
    ]);

    $unmanagedSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Dark',
        'sort_title' => 'dark',
        'year' => 2017,
        'managed' => false,
    ]);
    $unmanagedFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $sonarr->id,
        'size' => 3_000_000_000,
    ]);
    Episode::factory()->create([
        'series_id' => $unmanagedSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $unmanagedFile->id,
    ]);

    $emptySeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Fallout',
        'sort_title' => 'fallout',
        'year' => 2024,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $emptySeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => null,
    ]);

    $this->get(route('series.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('series/Index')
            ->has('series.data', 4)
            ->where('series.data.0.title', 'Andor')
            ->where('series.data.0.fileCount', 1)
            ->where('series.data.0.matchesProfileCount', 1)
            ->where('series.data.0.size', 2_000_000_000)
            ->where('summary.total', 4)
            ->where('summary.matchesProfile', 1)
            ->where('summary.needsWork', 1)
            ->where('summary.unmanaged', 1)
            ->where('summary.managed', 3)
            ->where('summary.totalFiles', 3)
            ->where('summary.totalSize', 10_000_000_000),
        );

    $this->get(route('series.index', ['filter' => 'needs_work']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('series.data', 1)
            ->where('series.data.0.title', 'Severance'),
        );

    $this->get(route('series.index', ['filter' => 'unmanaged']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('series.data', 1)
            ->where('series.data.0.title', 'Dark'),
        );

    $this->get(route('series.index', ['filter' => 'no_file']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('series.data', 1)
            ->where('series.data.0.title', 'Fallout'),
        );

    $this->get(route('series.index', ['search' => 'sev']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('series.data', 1)
            ->where('series.data.0.title', 'Severance'),
        );

    $this->get(route('series.index', ['sort' => 'year', 'direction' => 'desc']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('series.data.0.title', 'Fallout')
            ->where('series.data.3.title', 'Dark'),
        );
});

test('shows series detail grouped by season descending with specials last and episode file details', function () {
    $sonarr = ArrConnection::factory()->sonarr()->create(['name' => 'Sonarr TV']);
    $series = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Breaking Bad',
    ]);

    $s1File = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $sonarr->id]);
    $s2File = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'media_info' => [
            'container' => 'matroska',
            'duration' => 2800.0,
            'faststart' => null,
            'video' => [['index' => 0, 'codec' => 'hevc', 'width' => 1920, 'height' => 1080]],
            'audio' => [['index' => 1, 'codec' => 'ac3', 'channels' => 6, 'language' => 'eng']],
            'subtitles' => [],
        ],
        'checks' => [
            ['area' => 'video', 'label' => 'Video codec', 'passed' => false, 'detail' => 'The video is HEVC; it needs to be H.264.'],
        ],
        'planned_steps' => ['Encode video #0 to H.264.'],
    ]);
    $specialFile = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $sonarr->id]);

    Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 0,
        'episode_number' => 1,
        'title' => 'Mini Episode',
        'media_file_id' => $specialFile->id,
    ]);
    Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'Pilot',
        'media_file_id' => $s1File->id,
    ]);
    $s2Episode = Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 2,
        'episode_number' => 1,
        'title' => 'Seven Thirty-Seven',
        'overview' => 'Walt and Jesse realize how dire their situation is.',
        'media_file_id' => $s2File->id,
    ]);
    Conversion::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'media_file_id' => $s2File->id,
        'path' => $s2File->path,
        'status' => ConversionStatus::Failed,
        'error' => 'Encoder failed',
        'finished_at' => now(),
    ]);

    $this->get(route('series.show', $series))
        ->assertInertia(fn (Assert $page) => $page
            ->component('series/Show')
            ->where('series.title', 'Breaking Bad')
            ->has('seasons', 3)
            ->where('seasons.0.seasonNumber', 2)
            ->where('seasons.0.needsWorkCount', 1)
            ->where('seasons.0.episodes.0.title', 'Seven Thirty-Seven')
            ->where('seasons.1.seasonNumber', 1)
            ->where('seasons.2.seasonNumber', 0),
        );

    $this->get(route('series.episodes.show', [$series, $s2Episode]))
        ->assertInertia(fn (Assert $page) => $page
            ->component('series/EpisodeShow')
            ->where('series.title', 'Breaking Bad')
            ->where('episode.title', 'Seven Thirty-Seven')
            ->where('episode.overview', 'Walt and Jesse realize how dire their situation is.')
            ->where('episode.file.plannedSteps.0', 'Encode video #0 to H.264.')
            ->where('history.0.error', 'Encoder failed'),
        );
});

test('toggles series, season, and episode managed state, queues conversions, re-analyses, and triggers Sonarr sync', function () {
    Queue::fake();
    Storage::fake();
    Storage::put('tv/S01E01.mkv', 'video-1');
    Storage::put('tv/S01E02.mkv', 'video-2');
    Storage::put('tv/S02E01.mkv', 'video-3');

    $sonarr = ArrConnection::factory()->sonarr()->create(['enabled' => true]);
    ArrConnection::factory()->create(['enabled' => true]);
    ArrConnection::factory()->sonarr()->create(['enabled' => false]);

    $series = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_id' => 77,
        'managed' => true,
    ]);

    $ep1File = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_path' => Storage::path('tv/S01E01.mkv'),
        'path' => Storage::path('tv/S01E01.mkv'),
    ]);
    $ep2File = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_path' => Storage::path('tv/S01E02.mkv'),
        'path' => Storage::path('tv/S01E02.mkv'),
    ]);
    $s2File = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_path' => Storage::path('tv/S02E01.mkv'),
        'path' => Storage::path('tv/S02E01.mkv'),
    ]);

    $ep1 = Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $ep1File->id,
        'managed' => true,
    ]);
    $ep2 = Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => $ep2File->id,
        'managed' => true,
    ]);
    $s2ep1 = Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 2,
        'episode_number' => 1,
        'media_file_id' => $s2File->id,
        'managed' => true,
    ]);

    $this->patch(route('series.managed', $series))->assertRedirect();
    expect($series->fresh()?->managed)->toBeFalse();

    $this->patch(route('series.managed', $series))->assertRedirect();
    expect($series->fresh()?->managed)->toBeTrue();

    $this->patch(route('series.seasons.managed', [$series, 2]))->assertRedirect();
    expect($s2ep1->fresh()?->managed)->toBeFalse()
        ->and($ep1->fresh()?->managed)->toBeTrue();

    $this->patch(route('series.episodes.managed', [$series, $ep2]))->assertRedirect();
    expect($ep2->fresh()?->managed)->toBeFalse();

    $this->post(route('series.convert', $series), ['season' => 1])->assertRedirect();

    $conversion = Conversion::query()->sole();
    expect($conversion->media_file_id)->toBe($ep1File->id)
        ->and($conversion->arr_connection_id)->toBe($sonarr->id)
        ->and($conversion->arr_entity_id)->toBe(77)
        ->and($conversion->status)->toBe(ConversionStatus::Queued);

    $this->post(route('series.episodes.convert', [$series, $ep2]))->assertRedirect();
    expect(Conversion::query()->count())->toBe(2);

    $this->post(route('series.episodes.analyse', [$series, $ep1]))->assertRedirect();
    expect($ep1File->fresh()?->status)->toBe(MediaFileStatus::Pending);
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $ep1File->id && $job->force === true);

    $this->post(route('series.sync'))->assertRedirect();
    Queue::assertPushed(SyncArrLibraryJob::class, 1);
    Queue::assertPushed(SyncArrLibraryJob::class, fn (SyncArrLibraryJob $job): bool => $job->arrConnectionId === $sonarr->id);
    expect($sonarr->fresh()?->syncing_at)->not->toBeNull();
});

test('mass edits selected series: manage, unmanage, convert needs work, and re-analyse', function () {
    Queue::fake();
    Storage::fake();
    Storage::put('tv/ShowA.S01E01E02.mkv', 'video-1');
    Storage::put('tv/ShowA.S01E03.mkv', 'video-2');

    $sonarr = ArrConnection::factory()->sonarr()->create();

    $showA = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_id' => 201,
        'managed' => true,
    ]);
    $showB = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_id' => 202,
        'managed' => true,
    ]);

    $sharedFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_path' => Storage::path('tv/ShowA.S01E01E02.mkv'),
        'path' => Storage::path('tv/ShowA.S01E01E02.mkv'),
    ]);
    $unmanagedEpFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_path' => Storage::path('tv/ShowA.S01E03.mkv'),
        'path' => Storage::path('tv/ShowA.S01E03.mkv'),
    ]);
    $showBFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $sonarr->id,
    ]);

    Episode::factory()->create([
        'series_id' => $showA->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $sharedFile->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $showA->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => $sharedFile->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $showA->id,
        'season_number' => 1,
        'episode_number' => 3,
        'media_file_id' => $unmanagedEpFile->id,
        'managed' => false,
    ]);
    Episode::factory()->create([
        'series_id' => $showB->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $showBFile->id,
        'managed' => true,
    ]);

    $this->post(route('series.bulk'), [
        'ids' => [$showA->id],
        'action' => 'unmanage',
    ])->assertRedirect();

    expect($showA->fresh()?->managed)->toBeFalse()
        ->and($showB->fresh()?->managed)->toBeTrue();

    $this->post(route('series.bulk'), [
        'ids' => [$showA->id],
        'action' => 'manage',
    ])->assertRedirect();

    expect($showA->fresh()?->managed)->toBeTrue();

    $this->post(route('series.bulk'), [
        'ids' => [$showA->id],
        'action' => 'convert',
    ])->assertRedirect();

    $conversion = Conversion::query()->sole();
    expect($conversion->media_file_id)->toBe($sharedFile->id)
        ->and($conversion->arr_entity_id)->toBe(201);

    $this->post(route('series.bulk'), [
        'ids' => [$showA->id],
        'action' => 'analyse',
    ])->assertRedirect();

    expect($sharedFile->fresh()?->status)->toBe(MediaFileStatus::Pending)
        ->and($unmanagedEpFile->fresh()?->status)->toBe(MediaFileStatus::Pending)
        ->and($showBFile->fresh()?->status)->toBe(MediaFileStatus::MatchesProfile);

    Queue::assertPushed(AnalyseLibraryFileJob::class, 2);
});

test('gates managed counts and bulk convert on series.managed and returns adjacent episodes', function () {
    Storage::fake();
    Storage::put('tv/Unmanaged.S01E01.mkv', 'video-1');

    $sonarr = ArrConnection::factory()->sonarr()->create();

    $unmanagedSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Unmanaged Show',
        'sort_title' => 'unmanaged show',
        'managed' => false,
    ]);

    $needsWorkFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
        'arr_path' => Storage::path('tv/Unmanaged.S01E01.mkv'),
        'path' => Storage::path('tv/Unmanaged.S01E01.mkv'),
    ]);
    $directFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $sonarr->id,
    ]);

    $ep1 = Episode::factory()->create([
        'series_id' => $unmanagedSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'First',
        'media_file_id' => $needsWorkFile->id,
        'managed' => true,
    ]);
    $ep2 = Episode::factory()->create([
        'series_id' => $unmanagedSeries->id,
        'season_number' => 1,
        'episode_number' => 2,
        'title' => 'Second',
        'media_file_id' => $directFile->id,
        'managed' => true,
    ]);
    $ep3 = Episode::factory()->create([
        'series_id' => $unmanagedSeries->id,
        'season_number' => 2,
        'episode_number' => 1,
        'title' => 'Third',
        'media_file_id' => null,
        'managed' => true,
    ]);

    $this->get(route('series.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('series.data.0.fileCount', 2)
            ->where('series.data.0.managedFileCount', 0)
            ->where('series.data.0.matchesProfileCount', 0)
            ->where('series.data.0.needsWorkCount', 0),
        );

    $this->get(route('series.show', $unmanagedSeries))
        ->assertInertia(fn (Assert $page) => $page
            ->where('series.managedFileCount', 0)
            ->where('series.matchesProfileCount', 0)
            ->where('series.needsWorkCount', 0)
            ->where('seasons.1.managedFileCount', 0)
            ->where('seasons.1.matchesProfileCount', 0),
        );

    $this->post(route('series.bulk'), [
        'ids' => [$unmanagedSeries->id],
        'action' => 'convert',
    ])->assertRedirect();

    expect(Conversion::query()->count())->toBe(0);

    $this->get(route('series.episodes.show', [$unmanagedSeries, $ep2]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('previousEpisode.id', $ep1->id)
            ->where('nextEpisode.id', $ep3->id),
        );
});

test('reads page size from cookie and clamps out-of-range page for series', function () {
    $sonarr = ArrConnection::factory()->sonarr()->create();

    Series::factory()->count(7)->create([
        'arr_connection_id' => $sonarr->id,
        'managed' => true,
    ]);

    $this->withUnencryptedCookie('cidarr_page_size_series', '5')
        ->get(route('series.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 5)
            ->where('series.currentPage', 1)
            ->where('series.lastPage', 2)
            ->has('series.data', 5),
        );

    $this->withUnencryptedCookie('cidarr_page_size_series', '5')
        ->get(route('series.index', ['page' => 5]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('series.currentPage', 2)
            ->where('series.lastPage', 2)
            ->where('series.total', 7)
            ->has('series.data', 2),
        );
});

test('excludes unmanaged active conversions from managed counts and exposes pending and issue counts on series show', function () {
    $sonarr = ArrConnection::factory()->sonarr()->create();
    $series = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Silo',
        'sort_title' => 'silo',
        'managed' => true,
    ]);

    $managedNeedsWorkFile = MediaFile::factory()->needsWork()->create(['arr_connection_id' => $sonarr->id]);
    $unmanagedConvertingFile = MediaFile::factory()->needsWork()->create(['arr_connection_id' => $sonarr->id]);
    $pendingFile = MediaFile::factory()->create(['arr_connection_id' => $sonarr->id, 'status' => MediaFileStatus::Pending]);
    $missingFile = MediaFile::factory()->create(['arr_connection_id' => $sonarr->id, 'status' => MediaFileStatus::Missing]);
    $errorFile = MediaFile::factory()->create(['arr_connection_id' => $sonarr->id, 'status' => MediaFileStatus::Error]);

    Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $managedNeedsWorkFile->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => $unmanagedConvertingFile->id,
        'managed' => false,
    ]);
    Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 3,
        'media_file_id' => $pendingFile->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 4,
        'media_file_id' => $missingFile->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $series->id,
        'season_number' => 1,
        'episode_number' => 5,
        'media_file_id' => $errorFile->id,
        'managed' => true,
    ]);

    Conversion::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'media_file_id' => $unmanagedConvertingFile->id,
        'path' => $unmanagedConvertingFile->path,
        'status' => ConversionStatus::Converting,
    ]);

    $this->get(route('series.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('series.data.0.needsWorkCount', 1)
            ->where('series.data.0.activeConversionCount', 0),
        );

    $this->get(route('series.show', $series))
        ->assertInertia(fn (Assert $page) => $page
            ->where('series.activeConversionCount', 0)
            ->where('series.needsWorkCount', 1)
            ->where('series.pendingCount', 1)
            ->where('series.issueCount', 2)
            ->where('seasons.0.activeConversionCount', 0)
            ->where('seasons.0.needsWorkCount', 1)
            ->where('seasons.0.pendingCount', 1)
            ->where('seasons.0.issueCount', 2),
        );
});

test('escapes wildcard characters in series search', function () {
    $sonarr = ArrConnection::factory()->sonarr()->create();

    Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Show_One',
        'sort_title' => 'show_one',
    ]);
    Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Show One',
        'sort_title' => 'show one',
    ]);
    Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => '100% Real',
        'sort_title' => '100% real',
    ]);
    Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => '1000 Real',
        'sort_title' => '1000 real',
    ]);
    Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Path\\Show',
        'sort_title' => 'path\\show',
    ]);

    $this->get(route('series.index', ['search' => 'Show_One']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('series.data', 1)
            ->where('series.data.0.title', 'Show_One'),
        );

    $this->get(route('series.index', ['search' => '100%']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('series.data', 1)
            ->where('series.data.0.title', '100% Real'),
        );

    $this->get(route('series.index', ['search' => '\\']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('series.data', 1)
            ->where('series.data.0.title', 'Path\\Show'),
        );
});

<?php

use App\Actions\BuildFfmpegCommand;
use App\Data\PlaybackProfile;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Jobs\AnalyseLibraryFileJob;
use App\Jobs\SyncArrLibraryJob;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('lists, filters, searches, and sorts movies with library summary counts', function () {
    $radarr = ArrConnection::factory()->create(['name' => 'Radarr']);

    $directFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $radarr->id,
        'size' => 2_000_000_000,
    ]);
    $needsWorkFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'size' => 8_000_000_000,
    ]);
    $unmanagedFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $radarr->id,
        'size' => 4_000_000_000,
    ]);

    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $directFile->id,
        'title' => 'Arrival',
        'sort_title' => 'arrival',
        'year' => 2016,
        'managed' => true,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $needsWorkFile->id,
        'title' => 'Dune',
        'sort_title' => 'dune',
        'year' => 2021,
        'managed' => true,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $unmanagedFile->id,
        'title' => 'Tenet',
        'sort_title' => 'tenet',
        'year' => 2020,
        'managed' => false,
    ]);

    $this->get(route('movies.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('movies/Index')
            ->has('movies.data', 3)
            ->where('movies.data.0.title', 'Arrival')
            ->where('summary.total', 3)
            ->where('summary.matchesProfile', 1)
            ->where('summary.needsWork', 1)
            ->where('summary.unmanaged', 1)
            ->where('summary.managed', 2)
            ->where('summary.totalSize', 14_000_000_000),
        );

    $this->get(route('movies.index', ['filter' => 'needs_work']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movies.data', 1)
            ->where('movies.data.0.title', 'Dune'),
        );

    $this->get(route('movies.index', ['filter' => 'unmanaged']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movies.data', 1)
            ->where('movies.data.0.title', 'Tenet'),
        );

    $this->get(route('movies.index', ['search' => 'arr']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movies.data', 1)
            ->where('movies.data.0.title', 'Arrival'),
        );

    $this->get(route('movies.index', ['sort' => 'year', 'direction' => 'desc']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('movies.data.0.title', 'Dune')
            ->where('movies.data.1.title', 'Tenet')
            ->where('movies.data.2.title', 'Arrival'),
        );
});

test('shows movie details with file tracks, compatibility checks, planned steps, and conversion history', function () {
    $radarr = ArrConnection::factory()->create(['name' => 'Radarr 4K']);
    $file = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'media_info' => [
            'container' => 'matroska',
            'duration' => 7200.0,
            'faststart' => null,
            'video' => [['index' => 0, 'codec' => 'hevc', 'width' => 3840, 'height' => 2160]],
            'audio' => [['index' => 1, 'codec' => 'dts', 'channels' => 6, 'language' => 'eng']],
            'subtitles' => [],
        ],
        'checks' => [
            ['area' => 'video', 'label' => 'Video codec', 'passed' => false, 'detail' => 'The video is HEVC; it needs to be H.264.'],
        ],
        'planned_steps' => ['Encode video #0 to H.264 1920×1080 at CRF 22.'],
    ]);
    $movie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $file->id,
        'title' => 'Blade Runner 2049',
    ]);
    Conversion::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $file->id,
        'path' => $file->path,
        'status' => ConversionStatus::Failed,
        'error' => 'Out of disk space',
        'finished_at' => now(),
    ]);

    $this->get(route('movies.show', $movie))
        ->assertInertia(fn (Assert $page) => $page
            ->component('movies/Show')
            ->where('movie.title', 'Blade Runner 2049')
            ->where('movie.file.status', MediaFileStatus::NeedsWork->value)
            ->where('movie.file.plannedSteps.0', 'Encode video #0 to H.264 1920×1080 at CRF 22.')
            ->where('movie.file.mediaInfo.video.0.codec', 'hevc')
            ->has('movie.file.checks', 1)
            ->has('history', 1)
            ->where('history.0.error', 'Out of disk space'),
        );
});

test('toggles managed, queues conversion, re-analyses, and triggers Radarr sync', function () {
    Queue::fake();
    Storage::fake();
    Storage::put('movies/Dune.mkv', 'video');
    $path = Storage::path('movies/Dune.mkv');

    $radarr = ArrConnection::factory()->create(['enabled' => true]);
    ArrConnection::factory()->sonarr()->create(['enabled' => true]);
    ArrConnection::factory()->create(['enabled' => false]);

    $file = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => $path,
        'path' => $path,
    ]);
    $movie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 55,
        'media_file_id' => $file->id,
        'managed' => true,
    ]);

    $this->patch(route('movies.managed', $movie))->assertRedirect();
    expect($movie->fresh()?->managed)->toBeFalse();

    $this->post(route('movies.convert', $movie))->assertRedirect();

    $conversion = Conversion::query()->sole();
    expect($conversion->media_file_id)->toBe($file->id)
        ->and($conversion->arr_connection_id)->toBe($radarr->id)
        ->and($conversion->arr_entity_id)->toBe(55)
        ->and($conversion->status)->toBe(ConversionStatus::Queued);

    $this->post(route('movies.analyse', $movie))->assertRedirect();
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $file->id && $job->force === true);

    $this->post(route('movies.sync'))->assertRedirect();
    Queue::assertPushed(SyncArrLibraryJob::class, 1);
    Queue::assertPushed(SyncArrLibraryJob::class, fn (SyncArrLibraryJob $job): bool => $job->arrConnectionId === $radarr->id);
    expect($radarr->fresh()?->syncing_at)->not->toBeNull();

    $this->get(route('movies.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('librarySync.active', true)
            ->where('librarySync.syncing', [$radarr->name]),
        );
});

test('mass edits selected movies: manage, unmanage, convert needs work, and re-analyse', function () {
    Queue::fake();
    Storage::fake();
    Storage::put('movies/First.mkv', 'video-1');
    Storage::put('movies/Second.mkv', 'video-2');

    $radarr = ArrConnection::factory()->create();

    $firstFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => Storage::path('movies/First.mkv'),
        'path' => Storage::path('movies/First.mkv'),
    ]);
    $secondFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => Storage::path('movies/Second.mkv'),
        'path' => Storage::path('movies/Second.mkv'),
    ]);
    $unselectedFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
    ]);

    $first = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 101,
        'media_file_id' => $firstFile->id,
        'managed' => true,
    ]);
    $second = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 102,
        'media_file_id' => $secondFile->id,
        'managed' => true,
    ]);
    $unselected = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 103,
        'media_file_id' => $unselectedFile->id,
        'managed' => true,
    ]);

    $this->post(route('movies.bulk'), [
        'ids' => [$first->id, $second->id],
        'action' => 'unmanage',
    ])->assertRedirect();

    expect($first->fresh()?->managed)->toBeFalse()
        ->and($second->fresh()?->managed)->toBeFalse()
        ->and($unselected->fresh()?->managed)->toBeTrue();

    $this->post(route('movies.bulk'), [
        'ids' => [$first->id],
        'action' => 'manage',
    ])->assertRedirect();

    expect($first->fresh()?->managed)->toBeTrue()
        ->and($second->fresh()?->managed)->toBeFalse();

    $this->post(route('movies.bulk'), [
        'ids' => [$first->id, $second->id],
        'action' => 'convert',
    ])->assertRedirect();

    $conversion = Conversion::query()->sole();
    expect($conversion->media_file_id)->toBe($firstFile->id)
        ->and($conversion->arr_entity_id)->toBe(101);

    $this->post(route('movies.bulk'), [
        'ids' => [$first->id, $second->id],
        'action' => 'analyse',
    ])->assertRedirect();

    expect($firstFile->fresh()?->status)->toBe(MediaFileStatus::Pending)
        ->and($secondFile->fresh()?->status)->toBe(MediaFileStatus::Pending)
        ->and($unselectedFile->fresh()?->status)->toBe(MediaFileStatus::NeedsWork);

    Queue::assertPushed(AnalyseLibraryFileJob::class, 2);
});

test('matches_profile filter and bulk convert require movies to be managed', function () {
    Storage::fake();
    Storage::put('movies/UnmanagedNeedsWork.mkv', 'video');

    $radarr = ArrConnection::factory()->create();

    $managedDirectFile = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $radarr->id]);
    $unmanagedDirectFile = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $radarr->id]);
    $unmanagedNeedsWorkFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
        'arr_path' => Storage::path('movies/UnmanagedNeedsWork.mkv'),
        'path' => Storage::path('movies/UnmanagedNeedsWork.mkv'),
    ]);

    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $managedDirectFile->id,
        'title' => 'Managed Direct',
        'managed' => true,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $unmanagedDirectFile->id,
        'title' => 'Unmanaged Direct',
        'managed' => false,
    ]);
    $unmanagedNeedsWork = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $unmanagedNeedsWorkFile->id,
        'title' => 'Unmanaged Needs Work',
        'managed' => false,
    ]);

    $this->get(route('movies.index', ['filter' => 'matches_profile']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movies.data', 1)
            ->where('movies.data.0.title', 'Managed Direct'),
        );

    $this->post(route('movies.bulk'), [
        'ids' => [$unmanagedNeedsWork->id],
        'action' => 'convert',
    ])->assertRedirect();

    expect(Conversion::query()->count())->toBe(0);
});

test('reads page size from cookie, prefers query param, and clamps out-of-range page', function () {
    $radarr = ArrConnection::factory()->create();

    Movie::factory()->count(8)->create([
        'arr_connection_id' => $radarr->id,
        'managed' => true,
    ]);

    $this->withUnencryptedCookie('cidarr_page_size_movies', '5')
        ->get(route('movies.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 5)
            ->where('movies.currentPage', 1)
            ->where('movies.lastPage', 2)
            ->has('movies.data', 5),
        );

    $this->withUnencryptedCookie('cidarr_page_size_movies', '5')
        ->get(route('movies.index', ['perPage' => 6]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 6)
            ->has('movies.data', 6),
        );

    $this->withUnencryptedCookie('cidarr_page_size_movies', '5')
        ->get(route('movies.index', ['page' => 9]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('movies.currentPage', 2)
            ->where('movies.lastPage', 2)
            ->where('movies.total', 8)
            ->has('movies.data', 3),
        );
});

test('escapes wildcard characters in movie search', function () {
    $radarr = ArrConnection::factory()->create();

    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'My_Movie',
        'sort_title' => 'my_movie',
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'My Movie',
        'sort_title' => 'my movie',
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => '100% Pure',
        'sort_title' => '100% pure',
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => '1000 Pure',
        'sort_title' => '1000 pure',
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'Back\\Slash',
        'sort_title' => 'back\\slash',
    ]);

    $this->get(route('movies.index', ['search' => 'My_Movie']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movies.data', 1)
            ->where('movies.data.0.title', 'My_Movie'),
        );

    $this->get(route('movies.index', ['search' => '100%']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movies.data', 1)
            ->where('movies.data.0.title', '100% Pure'),
        );

    $this->get(route('movies.index', ['search' => '\\']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movies.data', 1)
            ->where('movies.data.0.title', 'Back\\Slash'),
        );
});

test('forces a video re-encode only when the setting allows it', function () {
    Storage::fake();
    Storage::put('movies/compliant.mp4', 'data');

    $radarr = ArrConnection::factory()->create();
    $file = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $radarr->id,
        'path' => Storage::path('movies/compliant.mp4'),
    ]);
    $movie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $file->id,
    ]);

    $this->get(route('movies.show', $movie))
        ->assertInertia(fn (Assert $page) => $page->where('allowForceReencode', false));

    $this->post(route('movies.convert', $movie), ['force_reencode' => true])
        ->assertRedirect();

    $unforced = Conversion::query()->sole();
    expect($unforced->force_reencode)->toBeFalse();

    $unforced->delete();

    $this->put(route('settings.media-management.update'), [
        'recycle_bin' => false,
        'skip_free_space_check' => true,
        'allow_force_reencode' => true,
    ])->assertSessionHasNoErrors();

    $this->get(route('movies.show', $movie))
        ->assertInertia(fn (Assert $page) => $page->where('allowForceReencode', true));

    $this->post(route('movies.convert', $movie), ['force_reencode' => true])
        ->assertRedirect();

    expect(Conversion::query()->sole()->force_reencode)->toBeTrue();

    $info = mediaInfoWithStreams([
        compliantVideo(),
        audioTrack('aac', 2, disposition: ['default' => 1]),
    ]);

    $normal = app(BuildFfmpegCommand::class)->handle($info, PlaybackProfile::universal(), 'in.mp4', 'out.mp4');
    $forced = app(BuildFfmpegCommand::class)->handle($info, PlaybackProfile::universal(), 'in.mp4', 'out.mp4', forceReencode: true);

    expect($normal->reencodesVideo())->toBeFalse()
        ->and($forced->reencodesVideo())->toBeTrue();
});

test('keeps files that matched their profile before the status was renamed', function () {
    $radarr = ArrConnection::factory()->create();
    $file = MediaFile::factory()->create(['arr_connection_id' => $radarr->id]);
    Movie::factory()->create(['arr_connection_id' => $radarr->id, 'media_file_id' => $file->id]);
    DB::table('media_files')->where('id', $file->id)->update(['status' => 'direct_play']);

    (require database_path('migrations/2027_01_02_150347_rename_direct_play_status_of_media_files.php'))->up();

    $this->get(route('movies.index', ['filter' => 'matches_profile']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movies.data', 1)
            ->where('movies.data.0.status', 'matches_profile'));
});

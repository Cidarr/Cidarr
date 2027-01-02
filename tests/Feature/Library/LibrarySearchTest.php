<?php

use App\Enums\AuthenticationRequired;
use App\Enums\MediaFileStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ArrConnection;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Series;
use App\Models\User;

test('returns matching movies and series ordered by relevance with expected metadata and cap of six per type', function () {
    $this->actingAs(User::factory()->create());

    $radarr = ArrConnection::factory()->create(['name' => 'Radarr']);
    $sonarr = ArrConnection::factory()->sonarr()->create(['name' => 'Sonarr']);

    $needsWorkMovieFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $radarr->id,
    ]);

    $duneContains = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'The Dune Chronicles',
        'year' => 2000,
        'poster_url' => null,
        'managed' => false,
    ]);
    $duneTwo = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $needsWorkMovieFile->id,
        'title' => 'Dune: Part Two',
        'year' => 2024,
        'poster_url' => 'https://example.test/dune-2.jpg',
        'managed' => true,
    ]);
    $duneOne = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'Dune',
        'year' => 2021,
        'poster_url' => 'https://example.test/dune-1.jpg',
        'managed' => true,
    ]);

    foreach (range(1, 5) as $index) {
        Movie::factory()->create([
            'arr_connection_id' => $radarr->id,
            'title' => "Beyond Dune {$index}",
            'year' => 2010 + $index,
        ]);
    }

    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'Arrival',
        'year' => 2016,
    ]);

    $seriesContains = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Children of Dune',
        'year' => 2003,
        'poster_url' => null,
        'managed' => false,
    ]);
    $unmanagedSeriesFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
    ]);
    Episode::factory()->create([
        'series_id' => $seriesContains->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $unmanagedSeriesFile->id,
        'managed' => true,
    ]);

    $seriesStartsWith = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Dune: Prophecy',
        'year' => 2024,
        'poster_url' => 'https://example.test/dune-prophecy.jpg',
        'managed' => true,
    ]);
    $sharedNeedsWorkFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
    ]);
    $unmanagedEpisodeFile = MediaFile::factory()->needsWork()->create([
        'arr_connection_id' => $sonarr->id,
    ]);
    Episode::factory()->create([
        'series_id' => $seriesStartsWith->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => $sharedNeedsWorkFile->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $seriesStartsWith->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => $sharedNeedsWorkFile->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $seriesStartsWith->id,
        'season_number' => 1,
        'episode_number' => 3,
        'media_file_id' => $unmanagedEpisodeFile->id,
        'managed' => false,
    ]);

    foreach (range(1, 6) as $index) {
        Series::factory()->create([
            'arr_connection_id' => $sonarr->id,
            'title' => "Tales of Dune {$index}",
            'year' => 2010 + $index,
        ]);
    }

    $response = $this->getJson(route('library.search', ['q' => 'dune']))
        ->assertOk();

    $response->assertJsonCount(6, 'movies')
        ->assertJsonCount(6, 'series')
        ->assertJsonPath('movies.0', [
            'id' => $duneOne->id,
            'title' => 'Dune',
            'year' => 2021,
            'posterUrl' => 'https://example.test/dune-1.jpg',
            'managed' => true,
            'status' => 'no_file',
            'url' => route('movies.show', $duneOne, absolute: false),
        ])
        ->assertJsonPath('movies.1', [
            'id' => $duneTwo->id,
            'title' => 'Dune: Part Two',
            'year' => 2024,
            'posterUrl' => 'https://example.test/dune-2.jpg',
            'managed' => true,
            'status' => 'needs_work',
            'url' => route('movies.show', $duneTwo, absolute: false),
        ])
        ->assertJsonPath('series.0', [
            'id' => $seriesStartsWith->id,
            'title' => 'Dune: Prophecy',
            'year' => 2024,
            'posterUrl' => 'https://example.test/dune-prophecy.jpg',
            'managed' => true,
            'status' => 'needs_work',
            'needsWorkCount' => 1,
            'url' => route('series.show', $seriesStartsWith, absolute: false),
        ])
        ->assertJsonPath('series.1', [
            'id' => $seriesContains->id,
            'title' => 'Children of Dune',
            'year' => 2003,
            'posterUrl' => null,
            'managed' => false,
            'status' => 'no_file',
            'needsWorkCount' => 0,
            'url' => route('series.show', $seriesContains, absolute: false),
        ]);

    expect($response->json('movies.0.url'))->toStartWith('/movies/');
    expect($response->json('series.0.url'))->toStartWith('/series/');

    expect(collect($response->json('movies'))->pluck('id')->all())
        ->not->toContain($duneContains->id);
});

test('matches movies by numeric year', function () {
    $this->actingAs(User::factory()->create());

    $radarr = ArrConnection::factory()->create();

    $matching = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'Arrival',
        'year' => 2016,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'Tenet',
        'year' => 2020,
    ]);

    $this->getJson(route('library.search', ['q' => '2016']))
        ->assertOk()
        ->assertJsonCount(1, 'movies')
        ->assertJsonPath('movies.0.id', $matching->id);
});

test('escapes LIKE wildcard characters in search queries', function () {
    $this->actingAs(User::factory()->create());

    $radarr = ArrConnection::factory()->create();

    $percentMovie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => '100% Wolf',
        'year' => 2020,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => '1000 Ways',
        'year' => 2019,
    ]);
    $underscoreMovie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'A_B Test',
        'year' => 2021,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'AxB Test',
        'year' => 2021,
    ]);
    $backslashMovie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'Foo\\Bar',
        'year' => 2022,
    ]);
    Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'title' => 'FooBar',
        'year' => 2022,
    ]);

    $this->getJson(route('library.search', ['q' => '%']))
        ->assertOk()
        ->assertJsonCount(1, 'movies')
        ->assertJsonPath('movies.0.id', $percentMovie->id);

    $this->getJson(route('library.search', ['q' => '_']))
        ->assertOk()
        ->assertJsonCount(1, 'movies')
        ->assertJsonPath('movies.0.id', $underscoreMovie->id);

    $this->getJson(route('library.search', ['q' => '\\']))
        ->assertOk()
        ->assertJsonCount(1, 'movies')
        ->assertJsonPath('movies.0.id', $backslashMovie->id);
});

test('returns empty arrays when query is empty or whitespace', function () {
    $this->actingAs(User::factory()->create());

    Movie::factory()->create(['title' => 'Dune']);
    Series::factory()->create(['title' => 'Andor']);

    $this->getJson(route('library.search'))
        ->assertOk()
        ->assertExactJson(['movies' => [], 'series' => []]);

    $this->getJson(route('library.search', ['q' => '   ']))
        ->assertOk()
        ->assertExactJson(['movies' => [], 'series' => []]);
});

test('derives managed series status from managed episode files', function () {
    $this->actingAs(User::factory()->create());

    $sonarr = ArrConnection::factory()->sonarr()->create();

    $matchesProfileSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Status 1 Matches Profile',
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $matchesProfileSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $sonarr->id])->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $matchesProfileSeries->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => MediaFile::factory()->create([
            'arr_connection_id' => $sonarr->id,
            'status' => MediaFileStatus::Error,
        ])->id,
        'managed' => false,
    ]);

    $pendingSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Status 2 Pending',
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $pendingSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $sonarr->id])->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $pendingSeries->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => MediaFile::factory()->create([
            'arr_connection_id' => $sonarr->id,
            'status' => MediaFileStatus::Pending,
        ])->id,
        'managed' => true,
    ]);

    $missingSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Status 3 Missing',
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $missingSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => MediaFile::factory()->create([
            'arr_connection_id' => $sonarr->id,
            'status' => MediaFileStatus::Pending,
        ])->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $missingSeries->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => MediaFile::factory()->create([
            'arr_connection_id' => $sonarr->id,
            'status' => MediaFileStatus::Missing,
        ])->id,
        'managed' => true,
    ]);

    $errorSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Status 4 Error',
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $errorSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => MediaFile::factory()->create([
            'arr_connection_id' => $sonarr->id,
            'status' => MediaFileStatus::Missing,
        ])->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $errorSeries->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => MediaFile::factory()->create([
            'arr_connection_id' => $sonarr->id,
            'status' => MediaFileStatus::Error,
        ])->id,
        'managed' => true,
    ]);

    $needsWorkSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Status 5 Needs Work',
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $needsWorkSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => MediaFile::factory()->create([
            'arr_connection_id' => $sonarr->id,
            'status' => MediaFileStatus::Error,
        ])->id,
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $needsWorkSeries->id,
        'season_number' => 1,
        'episode_number' => 2,
        'media_file_id' => MediaFile::factory()->needsWork()->create(['arr_connection_id' => $sonarr->id])->id,
        'managed' => true,
    ]);

    $noFileSeries = Series::factory()->create([
        'arr_connection_id' => $sonarr->id,
        'title' => 'Status 6 No File',
        'managed' => true,
    ]);
    Episode::factory()->create([
        'series_id' => $noFileSeries->id,
        'season_number' => 1,
        'episode_number' => 1,
        'media_file_id' => null,
        'managed' => true,
    ]);

    $this->getJson(route('library.search', ['q' => 'Status']))
        ->assertOk()
        ->assertJsonPath('series.0.status', 'matches_profile')
        ->assertJsonPath('series.0.needsWorkCount', 0)
        ->assertJsonPath('series.1.status', 'pending')
        ->assertJsonPath('series.2.status', 'missing')
        ->assertJsonPath('series.3.status', 'error')
        ->assertJsonPath('series.4.status', 'needs_work')
        ->assertJsonPath('series.4.needsWorkCount', 1)
        ->assertJsonPath('series.5.status', 'no_file');
});

test('requires authentication when authentication is enabled', function () {
    User::factory()->create();
    AuthenticationRequired::Enabled->save();

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.20'])
        ->get(route('library.search', ['q' => 'dune']))
        ->assertRedirect(route('login'));
});

test('returns 401 json without polluting intended url for unauthenticated json requests while keeping inertia redirects', function () {
    $user = User::factory()->create();
    AuthenticationRequired::Enabled->save();

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.20'])
        ->getJson(route('library.search', ['q' => 'dune']))
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);

    expect(session()->get('url.intended'))->toBeNull();

    $this->post(route('login.store'), [
        'username' => $user->username,
        'password' => 'password',
    ])->assertRedirect(route('activity.queue', absolute: false));

    auth()->logout();

    $inertiaVersion = app(HandleInertiaRequests::class)->version(request()) ?? '';

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.20'])
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $inertiaVersion,
            'Accept' => 'application/json',
        ])
        ->get(route('movies.index'))
        ->assertRedirect(route('login'));
});

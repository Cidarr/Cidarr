<?php

use App\Actions\AnalyseLibraryFile;
use App\Actions\ProcessConversion;
use App\Actions\SyncArrLibrary;
use App\Enums\ArrType;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Http\Integrations\Arr\Requests\GetEpisodeFiles;
use App\Http\Integrations\Arr\Requests\GetEpisodes;
use App\Http\Integrations\Arr\Requests\GetMovies;
use App\Http\Integrations\Arr\Requests\GetSeries;
use App\Http\Integrations\Arr\Requests\GetTags;
use App\Jobs\AnalyseLibraryFileJob;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    Storage::fake();
    fakeMountPoints(Storage::path(''));
});

function probeJson60Fps(): string
{
    return collect([
        'format' => [
            'filename' => 'clip.mp4',
            'format_name' => 'mov,mp4,m4a,3gp,3g2,mj2',
            'duration' => '60.0',
            'size' => '1000000',
            'bit_rate' => '133333',
        ],
        'streams' => [
            [
                'index' => 0,
                'codec_type' => 'video',
                'codec_name' => 'h264',
                'profile' => 'High',
                'level' => 42,
                'width' => 1920,
                'height' => 1080,
                'sample_aspect_ratio' => '1:1',
                'avg_frame_rate' => '60/1',
                'r_frame_rate' => '60/1',
                'pix_fmt' => 'yuv420p',
                'field_order' => 'progressive',
                'color_primaries' => 'bt709',
                'refs' => 4,
            ],
            [
                'index' => 1,
                'codec_type' => 'audio',
                'codec_name' => 'aac',
                'channels' => 2,
                'sample_rate' => '48000',
                'disposition' => ['default' => 1],
                'tags' => ['language' => 'eng'],
            ],
        ],
    ])->toJson();
}

test('resolves manual override over arr tag match over default profile in analysis and conversion', function () {
    Storage::put('tag-match.mp4', pack('N', 8).'moov'.pack('N', 8).'mdat');
    Storage::put('manual-override.mp4', pack('N', 8).'moov'.pack('N', 8).'mdat');
    $tagPath = Storage::path('tag-match.mp4');
    $overridePath = Storage::path('manual-override.mp4');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::result(output: probeJson60Fps()),
    ]);

    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $smooth60 = Profile::factory()->create([
        'name' => 'Smooth 60',
        'is_default' => false,
        'max_long_side' => 1920,
        'max_short_side' => 1080,
        'max_frame_rate' => 60.0,
        'arr_tags' => ['60fps'],
    ]);

    $taggedFile = MediaFile::factory()->create(['path' => $tagPath, 'arr_path' => $tagPath]);
    Movie::factory()->create([
        'media_file_id' => $taggedFile->id,
        'profile_id' => null,
        'arr_tags' => ['60fps'],
    ]);

    $overrideFile = MediaFile::factory()->create(['path' => $overridePath, 'arr_path' => $overridePath]);
    Movie::factory()->create([
        'media_file_id' => $overrideFile->id,
        'profile_id' => $universal->id,
        'arr_tags' => ['60fps'],
    ]);

    app(AnalyseLibraryFile::class)->handle($taggedFile);
    app(AnalyseLibraryFile::class)->handle($overrideFile);

    expect($taggedFile->fresh()->status)->toBe(MediaFileStatus::MatchesProfile)
        ->and($taggedFile->fresh()->profile_id)->toBe($smooth60->id)
        ->and($taggedFile->fresh()->profile_rules_hash)->toBe($smooth60->rules_hash)
        ->and($overrideFile->fresh()->status)->toBe(MediaFileStatus::NeedsWork)
        ->and($overrideFile->fresh()->profile_id)->toBe($universal->id);

    $conversion = Conversion::factory()->create([
        'path' => $tagPath,
        'media_file_id' => $taggedFile->id,
    ]);

    app(ProcessConversion::class)->handle($conversion);

    expect($conversion->fresh()->status)->toBe(ConversionStatus::Skipped);
});

test('syncs Radarr and Sonarr tags and queues re-analysis when a tag changes the effective profile', function () {
    Queue::fake();

    $smooth60 = Profile::factory()->create([
        'name' => 'Smooth 60',
        'arr_tags' => ['60fps'],
    ]);
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();

    $radarr = ArrConnection::factory()->create(['type' => ArrType::Radarr, 'url' => 'http://radarr:7878', 'api_version' => 'v3']);
    $sonarr = ArrConnection::factory()->create(['type' => ArrType::Sonarr, 'url' => 'http://sonarr:8989', 'api_version' => 'v3']);

    $movieFile = MediaFile::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_file_id' => 101,
        'arr_path' => '/movies/Film/Film.mp4',
        'path' => '/movies/Film/Film.mp4',
        'size' => 1000,
        'status' => MediaFileStatus::NeedsWork,
        'profile_id' => $universal->id,
        'profile_rules_hash' => $universal->rules_hash,
        'analysed_at' => now(),
    ]);
    $movie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_id' => 1,
        'media_file_id' => $movieFile->id,
        'arr_tags' => [],
    ]);

    Saloon::fake([
        GetMovies::class => MockResponse::make([
            [
                'id' => 1,
                'title' => 'Film',
                'sortTitle' => 'film',
                'year' => 2024,
                'monitored' => true,
                'tags' => [5],
                'movieFile' => [
                    'id' => 101,
                    'path' => '/movies/Film/Film.mp4',
                    'size' => 1000,
                    'quality' => ['quality' => ['name' => 'Bluray-1080p']],
                ],
            ],
        ]),
        GetTags::class => MockResponse::make([
            ['id' => 5, 'label' => '60FPS'],
        ]),
    ]);

    app(SyncArrLibrary::class)->syncConnection($radarr);

    expect($movie->fresh()->arr_tags)->toBe(['60fps']);
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $movieFile->id && $job->force);

    Queue::fake();
    Saloon::fake([
        GetSeries::class => MockResponse::make([
            [
                'id' => 10,
                'title' => 'Show',
                'sortTitle' => 'show',
                'year' => 2024,
                'monitored' => true,
                'tags' => [7],
            ],
        ]),
        GetTags::class => MockResponse::make([
            ['id' => 7, 'label' => '60fps'],
        ]),
        GetEpisodeFiles::class => MockResponse::make([]),
        GetEpisodes::class => MockResponse::make([]),
    ]);

    app(SyncArrLibrary::class)->syncConnection($sonarr);

    $series = Series::query()->where('arr_id', 10)->firstOrFail();
    expect($series->arr_tags)->toBe(['60fps'])
        ->and($smooth60->arr_tags)->toBe(['60fps']);
});

test('assigns profiles to movies and series individually and in bulk and queues re-analysis', function () {
    Queue::fake();

    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $custom = Profile::factory()->create(['name' => '4K Keep', 'max_long_side' => 3840, 'max_short_side' => 2160]);

    $movieFile = MediaFile::factory()->create([
        'status' => MediaFileStatus::MatchesProfile,
        'profile_id' => $universal->id,
        'profile_rules_hash' => $universal->rules_hash,
    ]);
    $movie = Movie::factory()->create(['media_file_id' => $movieFile->id]);

    $series = Series::factory()->create();
    $episodeFile = MediaFile::factory()->create([
        'status' => MediaFileStatus::MatchesProfile,
        'profile_id' => $universal->id,
        'profile_rules_hash' => $universal->rules_hash,
    ]);
    Episode::factory()->create(['series_id' => $series->id, 'media_file_id' => $episodeFile->id]);

    $this->actingAs($user)
        ->patch(route('movies.profile', $movie), ['profile_id' => $custom->id])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($movie->fresh()->profile_id)->toBe($custom->id);
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $movieFile->id && $job->force);

    Queue::fake();

    $this->actingAs($user)
        ->patch(route('series.profile', $series), ['profile_id' => $custom->id])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($series->fresh()->profile_id)->toBe($custom->id);
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $episodeFile->id && $job->force);

    Queue::fake();

    $this->actingAs($user)
        ->post(route('movies.bulk'), [
            'ids' => [$movie->id],
            'action' => 'profile',
            'profile_id' => null,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($movie->fresh()->profile_id)->toBeNull();

    $this->actingAs($user)
        ->post(route('series.bulk'), [
            'ids' => [$series->id],
            'action' => 'profile',
            'profile_id' => null,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($series->fresh()->profile_id)->toBeNull();
});

test('refuses to delete a profile that is assigned to any movie or series', function () {
    $user = User::factory()->create();
    $custom = Profile::factory()->create(['name' => 'Assigned Profile', 'is_default' => false]);
    Movie::factory()->create(['profile_id' => $custom->id]);

    $this->actingAs($user)
        ->delete(route('settings.profiles.destroy', $custom))
        ->assertSessionHasErrors('profile');

    expect($custom->fresh())->not->toBeNull();
});

test('queues re-analysis for affected files when profile rules change, but not on a rename', function () {
    Queue::fake();

    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $other = Profile::factory()->create(['name' => 'Separate', 'max_frame_rate' => 60.0]);

    $defaultFile = MediaFile::factory()->create([
        'status' => MediaFileStatus::MatchesProfile,
        'profile_id' => $universal->id,
        'profile_rules_hash' => $universal->rules_hash,
    ]);
    Movie::factory()->create(['media_file_id' => $defaultFile->id, 'profile_id' => null]);

    $otherFile = MediaFile::factory()->create([
        'status' => MediaFileStatus::MatchesProfile,
        'profile_id' => $other->id,
        'profile_rules_hash' => $other->rules_hash,
    ]);
    Movie::factory()->create(['media_file_id' => $otherFile->id, 'profile_id' => $other->id]);

    $base = [
        'is_default' => true,
        'max_long_side' => 1920,
        'max_short_side' => 1080,
        'max_frame_rate' => 30,
        'video_preset' => 'medium',
        'video_crf' => 22,
        'limit_max_bitrate' => false,
        'max_bitrate_uhd' => 12000,
        'max_bitrate_fhd' => 6000,
        'max_bitrate_hd' => 3000,
        'max_bitrate_sd' => 1500,
        'arr_tags' => '',
    ];

    $this->actingAs($user)
        ->put(route('settings.profiles.update', $universal), [...$base, 'name' => 'Universal Renamed'])
        ->assertSessionHasNoErrors();

    Queue::assertNothingPushed();

    $this->actingAs($user)
        ->put(route('settings.profiles.update', $universal), [...$base, 'name' => 'Universal Renamed', 'video_crf' => 20])
        ->assertSessionHasNoErrors();

    Queue::assertPushed(AnalyseLibraryFileJob::class, 1);
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $defaultFile->id && $job->force);
});

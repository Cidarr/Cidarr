<?php

use App\Actions\FindUploadFiles;
use App\Actions\QueueUploads;
use App\Data\StoredObject;
use App\Enums\ConversionStatus;
use App\Enums\UploadStatus;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\ServiceConnection;
use App\Models\Upload;
use App\Models\User;
use Aws\Command;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
    $this->actingAs(User::factory()->create());
    $this->radarr = ArrConnection::factory()->create(['last_synced_at' => now()]);
    $this->profile = Profile::query()->firstOrFail();
    $this->connection = ServiceConnection::factory()->create(['settings' => [
        'provider' => 'r2',
        'bucket' => 'my-library',
        'access_key' => 'access-key',
        'secret_key' => 'top-secret',
        'profile_ids' => [$this->profile->id],
        'arr_connection_ids' => [$this->radarr->id],
        'max_resolution' => 1080,
    ]]);
    bucketAnswers(fn (): array => Upload::query()->get()->flatMap->storedObjects()->map(fn (StoredObject $object): array => ['Key' => $object->key, 'Size' => $object->size])->all());
});

/**
 * @param  Closure(): array<int, array{Key: string, Size: int}>  $contents
 */
function bucketAnswers(Closure $contents): void
{
    $handler = fn (CommandInterface $command): PromiseInterface => $command->getName() === 'ListObjectsV2'
        ? Create::promiseFor(new Result(['Contents' => $contents(), 'IsTruncated' => false]))
        : throw new LogicException("Unexpected {$command->getName()}.");

    Storage::extend('s3', fn (Application $app, array $config): Filesystem => Storage::createS3Driver([...$config, 'handler' => $handler]));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function libraryFile(string $name, array $attributes = [], bool $managed = true): MediaFile
{
    $file = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => test()->radarr->id,
        'profile_id' => test()->profile->id,
        'path' => "/media/movies/{$name}.mp4",
        'size' => 1000,
        'file_size' => 1000,
        'file_mtime' => 1_700_000_000,
        'media_info' => ['video' => [['width' => 1920, 'height' => 1080]]],
        ...$attributes,
    ]);
    Movie::factory()->create(['arr_connection_id' => $file->arr_connection_id, 'media_file_id' => $file->id, 'managed' => $managed]);

    return $file;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function uploadedCopy(string $file, array $attributes = []): Upload
{
    return Upload::factory()->uploaded()->create([
        'service_connection_id' => test()->connection->id,
        'arr_connection_id' => test()->radarr->id,
        'path' => Storage::path($file),
        'object_key' => $file,
        'objects' => [['key' => $file, 'size' => Storage::size($file), 'modified_at' => Storage::lastModified($file)]],
        'file_size' => Storage::size($file),
        'file_mtime' => Storage::lastModified($file),
        ...$attributes,
    ]);
}

test('uploads the matching files that are not stored yet', function () {
    $new = libraryFile('new');
    $changed = libraryFile('changed', ['file_mtime' => 1_800_000_000]);
    Upload::factory()->uploaded()->create(['service_connection_id' => $this->connection->id, 'path' => $changed->path, 'size' => 900]);
    Upload::factory()->uploaded()->create(['service_connection_id' => $this->connection->id, 'path' => libraryFile('stored')->path, 'size' => 1000]);
    MediaFile::factory()->needsWork()->create(['arr_connection_id' => $this->radarr->id]);
    libraryFile('other profile', ['profile_id' => null]);
    libraryFile('other library', ['arr_connection_id' => ArrConnection::factory()->create()->id]);
    libraryFile('4K', ['media_info' => ['video' => [['width' => 3840, 'height' => 1600]]]]);
    libraryFile('unmanaged', managed: false);

    $this->getJson(route('settings.connect.sync.show', $this->connection))
        ->assertOk()
        ->assertJson(['all' => ['files' => 3, 'size' => 3000, 'newFiles' => 2, 'newSize' => 2000, 'storedSize' => 1900]]);

    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'all', 'delete_removed' => false])
        ->assertRedirect(route('activity.uploads'));

    expect(Upload::query()->where('status', UploadStatus::Queued)->pluck('path')->sort()->values()->all())->toBe([$changed->path, $new->path])
        ->and(Upload::query()->where('path', $changed->path)->sole()->hasStoredCopy())->toBeTrue();
});

test('can upload only the files Cidarr converted', function () {
    libraryFile('untouched');
    $converted = libraryFile('converted');
    Conversion::factory()->create(['path' => '/media/movies/converted.mkv', 'output_path' => $converted->path, 'status' => ConversionStatus::Done]);

    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'converted', 'delete_removed' => false]);

    expect(Upload::query()->sole()->path)->toBe($converted->path);
});

test('deletes copies of files that left the library only when asked to', function (bool $deleteRemoved) {
    $this->travel(-2)->hours();
    $kept = Upload::factory()->uploaded()->create(['service_connection_id' => $this->connection->id, 'arr_connection_id' => $this->radarr->id, 'path' => libraryFile('missing drive', ['status' => 'missing'])->path]);
    $left = Upload::factory()->uploaded()->create(['service_connection_id' => $this->connection->id, 'arr_connection_id' => $this->radarr->id, 'path' => Storage::path('movies/Left/Left.mp4')]);
    $this->travelBack();
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'root_folder_path' => Storage::path('movies')]);
    $notSyncedYet = Upload::factory()->uploaded()->create(['service_connection_id' => $this->connection->id, 'arr_connection_id' => $this->radarr->id]);

    $this->getJson(route('settings.connect.sync.show', $this->connection))->assertJson(['all' => ['removedFiles' => 1]]);
    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'all', 'delete_removed' => $deleteRemoved]);

    expect($left->fresh()?->is_removal)->toBe($deleteRemoved)
        ->and($kept->fresh()?->is_removal)->toBeFalse()
        ->and($notSyncedYet->fresh()?->is_removal)->toBeFalse();
})->with(['asked' => [true], 'not asked' => [false]]);

test('never counts files as removed while their drive is offline', function (Closure $disconnect) {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'root_folder_path' => Storage::path('movies')]);
    $this->travel(-2)->hours();
    $upload = uploadedCopy('movies/Nosferatu/Nosferatu.mp4');
    $this->travelBack();
    $disconnect();

    $this->getJson(route('settings.connect.sync.show', $this->connection))->assertJson(['all' => ['removedFiles' => 0]]);
    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'all', 'delete_removed' => true]);

    expect($upload->fresh()?->is_removal)->toBeFalse();
})->with([
    'folder is gone' => [fn () => Storage::deleteDirectory('movies')],
    'folder is empty' => [fn () => Storage::deleteDirectory('movies/Nosferatu')],
]);

test('keeps uploads in place when a Radarr connection is deleted and added again', function () {
    Storage::put('Show/Season 01/Episode.mp4', 'video');
    $this->connection->update(['settings' => [...$this->connection->settings, 'metadata' => false]]);
    $addLibrary = function (ArrConnection $radarr): void {
        $file = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $radarr->id, 'path' => Storage::path('Show/Season 01/Episode.mp4')]);
        Movie::factory()->create(['arr_connection_id' => $radarr->id, 'media_file_id' => $file->id, 'root_folder_path' => Storage::path('')]);
    };
    $addLibrary($this->radarr);
    $this->travel(-2)->hours();
    $upload = uploadedCopy('Show/Season 01/Episode.mp4');
    $this->travelBack();

    $this->radarr->delete();
    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'all', 'delete_removed' => true]);

    expect($upload->fresh())->status->toBe(UploadStatus::Uploaded)->is_removal->toBeFalse()
        ->and(app(FindUploadFiles::class)->keyFor($upload->fresh(), $this->connection->s3Settings()))->toBe('Show/Season 01/Episode.mp4');

    $addedAgain = ArrConnection::factory()->create();
    $addLibrary($addedAgain);
    app(QueueUploads::class)->adoptUploads($addedAgain);

    expect($upload->fresh()?->arr_connection_id)->toBe($addedAgain->id)
        ->and(app(FindUploadFiles::class)->keyFor($upload->fresh(), $this->connection->s3Settings()))->toBe('Show/Season 01/Episode.mp4');
});

test('does not replace a stored copy with a file the connection excludes', function () {
    Storage::put('movies/Nosferatu/4K.mp4', 'video');
    $file = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $this->radarr->id, 'profile_id' => $this->profile->id, 'path' => Storage::path('movies/Nosferatu/4K.mp4'), 'media_info' => ['video' => [['width' => 3840, 'height' => 2160]]]]);
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'media_file_id' => $file->id]);
    $upload = Upload::factory()->uploaded()->create(['service_connection_id' => $this->connection->id, 'arr_connection_id' => $this->radarr->id, 'path' => $file->path, 'object_key' => 'Nosferatu/1080p.mp4']);

    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'all', 'delete_removed' => false]);

    expect($upload->fresh()?->status)->toBe(UploadStatus::Uploaded);
});

test('uploads subtitles that were added after the video', function () {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    Storage::put('movies/Nosferatu/Nosferatu.en.srt', 'english');
    Storage::put('movies/Metropolis/Metropolis.mp4', 'video');
    $withNewSubtitle = uploadedCopy('movies/Nosferatu/Nosferatu.mp4');
    $unchanged = uploadedCopy('movies/Metropolis/Metropolis.mp4');

    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'all', 'delete_removed' => false]);

    expect($withNewSubtitle->fresh()?->status)->toBe(UploadStatus::Queued)
        ->and($unchanged->fresh()?->status)->toBe(UploadStatus::Uploaded);
});

test('adds the metadata to videos that were uploaded without it', function () {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $this->radarr->id, 'path' => Storage::path('movies/Nosferatu/Nosferatu.mp4')]);
    $upload = uploadedCopy('movies/Nosferatu/Nosferatu.mp4');

    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'converted', 'delete_removed' => false]);

    expect($upload->fresh()?->status)->toBe(UploadStatus::Queued);
});

test('offers to upload a file again when its copy was deleted from the bucket or replaced', function (Closure $remaining) {
    $file = libraryFile('deleted');
    $this->travel(-1)->minutes();
    $upload = Upload::factory()->uploaded()->create([
        'service_connection_id' => $this->connection->id,
        'path' => $file->path,
        'size' => 1000,
        'objects' => [['key' => 'deleted.mp4', 'size' => 1000, 'modified_at' => 1_700_000_000], ['key' => 'deleted.json', 'size' => 20, 'modified_at' => 1_700_000_000]],
    ]);
    $this->travelBack();
    bucketAnswers($remaining);

    $this->getJson(route('settings.connect.sync.show', $this->connection))->assertJson(['all' => ['newFiles' => 1], 'storageError' => null]);
    $this->post(route('settings.connect.sync.store', $this->connection), ['scope' => 'all', 'delete_removed' => false]);

    $queued = Upload::query()->where('path', $upload->path)->sole();
    expect($queued->status)->toBe(UploadStatus::Queued)
        ->and($queued->storedObjects()->pluck('key'))->not->toContain('deleted.mp4');
})->with([
    'everything deleted' => [fn (): array => []],
    'only the video deleted' => [fn (): array => [['Key' => 'deleted.json', 'Size' => 20]]],
    'video replaced' => [fn (): array => [['Key' => 'deleted.mp4', 'Size' => 999], ['Key' => 'deleted.json', 'Size' => 20]]],
]);

test('keeps every upload when the bucket can not be read', function () {
    $this->travel(-1)->minutes();
    Upload::factory()->uploaded()->create(['service_connection_id' => $this->connection->id, 'path' => libraryFile('stored')->path, 'size' => 1000]);
    $this->travelBack();
    bucketAnswers(fn (): array => throw new S3Exception('Denied', new Command('ListObjectsV2'), ['code' => 'AccessDenied']));

    $this->getJson(route('settings.connect.sync.show', $this->connection))
        ->assertOk()
        ->assertJson(['all' => ['newFiles' => 0, 'storedSize' => 1000]])
        ->assertJsonPath('storageError', 'This key is not allowed to list files in my-library. Give it permission to add, read and delete files.');
});

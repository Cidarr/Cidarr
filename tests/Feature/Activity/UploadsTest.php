<?php

use App\Enums\UploadStatus;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\ServiceConnection;
use App\Models\Upload;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    $this->connection = ServiceConnection::factory()->create(['name' => 'My website']);
});

test('shows what is uploading, waiting, failed and stored', function () {
    $movie = Movie::factory()->create(['media_file_id' => MediaFile::factory()->create(['path' => '/media/a.mp4'])->id]);
    $upload = fn (array $attributes) => Upload::factory()->for($this->connection)->create($attributes);
    $upload(['path' => '/media/a.mp4', 'status' => UploadStatus::Uploading, 'size' => 200, 'bytes_done' => 50, 'speed' => 10]);
    $upload(['path' => '/media/later.mp4', 'size' => 300, 'queued_at' => now()]);
    $upload(['path' => '/media/first.mp4', 'size' => 300, 'queued_at' => now(), 'priority' => Upload::EVENT_PRIORITY]);
    $upload(['path' => '/media/b.mp4', 'status' => UploadStatus::Failed, 'error' => 'It broke.']);
    Upload::factory()->uploaded()->for($this->connection)->create(['size' => 700]);

    $this->get(route('activity.uploads'))->assertInertia(fn (Assert $page) => $page
        ->component('activity/Uploads')
        ->where('uploads.count', 3)
        ->where('uploading.0.bytesDone', 50)
        ->where('uploading.0.mediaUrl', route('movies.show', $movie, absolute: false))
        ->where('queued.0.fileName', 'first.mp4')
        ->where('queuedCount', 2)
        ->where('queuedSize', 600)
        ->where('failed.0.error', 'It broke.')
        ->where('connections.0.storedFiles', 1)
        ->where('connections.0.storedSize', 700)
        ->has('recent', 1));
});

test('cancelling keeps the copy that was already stored', function () {
    $new = Upload::factory()->for($this->connection)->create();
    $stored = Upload::factory()->uploaded()->for($this->connection)->create(['status' => UploadStatus::Queued, 'is_removal' => true]);
    $running = Upload::factory()->for($this->connection)->create(['status' => UploadStatus::Uploading]);

    $this->post(route('activity.uploads.cancel', $new));
    $this->post(route('activity.uploads.cancel', $stored));
    $this->post(route('activity.uploads.cancel', $running));

    expect($new->fresh())->toBeNull()
        ->and($stored->fresh())->status->toBe(UploadStatus::Uploaded)->is_removal->toBeFalse()
        ->and($running->fresh()?->cancel_requested)->toBeTrue();
});

test('cancelling a file that started uploading a moment ago stops it instead of forgetting it', function () {
    $upload = Upload::factory()->create();
    Upload::query()->whereKey($upload->id)->update(['status' => UploadStatus::Uploading]);

    $upload->withdraw();

    expect($upload->fresh())->status->toBe(UploadStatus::Uploading)->cancel_requested->toBeTrue();
});

test('retries failed uploads', function () {
    $failed = Upload::factory()->for($this->connection)->create(['status' => UploadStatus::Failed, 'error' => 'It broke.', 'attempts' => 3]);
    $stored = Upload::factory()->uploaded()->for($this->connection)->create();

    $this->post(route('activity.uploads.retry-failed'));

    expect($failed->fresh())->status->toBe(UploadStatus::Queued)->error->toBeNull()->attempts->toBe(0)
        ->and($stored->fresh()?->status)->toBe(UploadStatus::Uploaded);
});

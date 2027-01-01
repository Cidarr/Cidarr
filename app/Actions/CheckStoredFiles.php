<?php

namespace App\Actions;

use App\Data\StoredObject;
use App\Enums\UploadStatus;
use App\Models\ServiceConnection;
use App\Models\Upload;
use App\Support\S3Storage;
use Illuminate\Support\Collection;

final readonly class CheckStoredFiles
{
    private const int TIMEOUT = 15;

    public function handle(ServiceConnection $connection): void
    {
        $settings = $connection->s3Settings();
        $startedAt = now()->startOfSecond();
        $sizes = S3Storage::connect($settings, self::TIMEOUT, retries: 1)->sizesIn($settings->folder);

        Upload::withoutTimestamps(fn () => $connection->uploads()
            ->whereIn('status', [UploadStatus::Queued, UploadStatus::Uploaded, UploadStatus::Failed])
            ->where('stored_size', '>', 0)
            ->where('updated_at', '<', $startedAt)
            ->eachById(fn (Upload $upload) => $this->forgetMissing($upload, $sizes)));
    }

    /**
     * @param  Collection<string, int>  $sizes
     */
    private function forgetMissing(Upload $upload, Collection $sizes): void
    {
        $stored = $upload->storedObjects();
        $present = $stored->filter(fn (StoredObject $object): bool => $sizes->get($object->key) === $object->size);

        if ($present->count() === $stored->count()) {
            return;
        }

        if ($present->isEmpty() && $upload->status === UploadStatus::Uploaded) {
            $upload->delete();

            return;
        }

        $upload->recordStoredObjects($present);

        if ($present->doesntContain('key', $upload->object_key)) {
            $upload->update(['file_size' => null, 'file_mtime' => null]);
        }
    }
}

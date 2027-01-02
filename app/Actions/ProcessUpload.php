<?php

namespace App\Actions;

use App\Data\LocalFile;
use App\Data\S3Settings;
use App\Data\StoredObject;
use App\Data\UnfinishedUpload;
use App\Data\UploadSettings;
use App\Enums\MediaFileStatus;
use App\Enums\UploadStatus;
use App\Exceptions\UploadFailed;
use App\Exceptions\UploadInterrupted;
use App\Models\MediaFile;
use App\Models\ServiceConnection;
use App\Models\Upload;
use App\Support\S3Storage;
use Aws\Exception\AwsException;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Throwable;

final readonly class ProcessUpload
{
    private const int MAX_ATTEMPTS = 3;

    private const int PROGRESS_INTERVAL_SECONDS = 1;

    public function __construct(
        private FindUploadFiles $findUploadFiles,
        private WriteUploadMetadata $writeUploadMetadata,
        private ExplainS3Error $explainS3Error,
        private ResolveMediaProfile $resolveMediaProfile,
        private CheckUploadResolution $checkUploadResolution,
    ) {}

    /**
     * @param  (Closure(): bool)|null  $isInterrupted
     */
    public function handle(Upload $upload, ?Closure $isInterrupted = null): void
    {
        $connection = $upload->serviceConnection;

        if ($connection === null || ! $this->claim($upload)) {
            return;
        }

        $settings = $connection->s3Settings();
        $storage = S3Storage::connect($settings);

        try {
            match (true) {
                $upload->cancel_requested => $this->cancel($upload, $storage),
                $upload->is_removal => $this->remove($upload, $storage, $connection),
                default => $this->store($upload, $storage, $settings, $connection, $isInterrupted ?? static fn (): bool => false),
            };

            $connection->fresh()?->forgetFailure();
        } catch (UploadFailed $exception) {
            rescue(fn () => $this->abandonUnfinished($upload, $storage), report: false);
            $this->fail($upload, $exception->getMessage());
        } catch (Throwable $exception) {
            $causes = $this->causesOf($exception);

            if ($causes->contains(fn (Throwable $cause): bool => $cause instanceof UploadInterrupted)) {
                $this->release($upload, $storage);

                return;
            }

            $error = $causes->first(fn (Throwable $cause): bool => $cause instanceof AwsException);

            if (! $error instanceof AwsException) {
                throw $exception;
            }

            $this->postpone($upload, $error, $settings);
        }
    }

    private function claim(Upload $upload): bool
    {
        $claimed = Upload::query()
            ->whereKey($upload->id)
            ->where('status', UploadStatus::Queued)
            ->update([
                'status' => UploadStatus::Uploading,
                'started_at' => now(),
                'bytes_done' => 0,
                'speed' => null,
            ]);

        if ($claimed === 0) {
            return false;
        }

        $upload->refresh();

        return true;
    }

    private function cancel(Upload $upload, S3Storage $storage): void
    {
        $this->abandonUnfinished($upload, $storage);
        $upload->leaveQueue();
    }

    private function remove(Upload $upload, S3Storage $storage, ServiceConnection $connection): void
    {
        $this->abandonUnfinished($upload, $storage);

        $upload->storedObjects()->each(function (StoredObject $object) use ($upload, $storage): void {
            $storage->delete($object->key);
            $upload->recordStoredObjects($upload->storedObjects()->reject(fn (StoredObject $stored): bool => $stored->key === $object->key));
        });

        Upload::query()->whereKey($upload->id)->where('status', UploadStatus::Uploading)->where('is_removal', true)->delete();
        Log::info("Deleted {$upload->fileName()} from {$connection->name}.", ['path' => $upload->path]);
    }

    /**
     * @param  Closure(): bool  $isInterrupted
     */
    private function store(Upload $upload, S3Storage $storage, S3Settings $settings, ServiceConnection $connection, Closure $isInterrupted): void
    {
        $mediaFile = MediaFile::query()->where('path', $upload->path)->latest('id')->first();

        if ($mediaFile?->status === MediaFileStatus::NeedsWork) {
            $this->cancel($upload, $storage);

            return;
        }

        $files = $this->findUploadFiles->handle($upload, $settings);
        $video = $files->first();

        if ($video === null) {
            throw new UploadFailed("Cidarr can't find {$upload->path}. Check that the drive is connected and that Cidarr can read the file.");
        }

        if (! $this->isAccepted($upload, $settings, $mediaFile)) {
            $this->cancel($upload, $storage);

            return;
        }

        $upload->update(['object_key' => $files->keys()->first()]);
        $this->ensureNameIsFree($upload);

        $metadata = $settings->metadata ? $this->writeUploadMetadata->handle($upload, $video) : null;
        $metadataKey = $this->findUploadFiles->metadataKeyFor($upload, $settings);

        try {
            $transferred = $this->storeFiles($upload, $storage, $metadata !== null ? $files->put($metadataKey, $metadata) : $files, $isInterrupted);
        } finally {
            File::delete($metadata->path ?? []);
        }

        $this->deleteOldObjects($upload, $storage, $files->keys()->when($settings->metadata, fn (Collection $keys): Collection => $keys->push($metadataKey)));

        Upload::query()
            ->whereKey($upload->id)
            ->where('status', UploadStatus::Uploading)
            ->update([
                'status' => UploadStatus::Uploaded,
                'cancel_requested' => false,
                'file_size' => $video->size,
                'file_mtime' => $video->modifiedAt,
                'bytes_done' => $transferred,
                'speed' => null,
                'error' => null,
                'attempts' => 0,
                'finished_at' => now(),
            ]);

        Log::info($transferred > 0 ? "Uploaded {$upload->fileName()} to {$connection->name}." : "Updated {$upload->fileName()} on {$connection->name}.", [
            'path' => $upload->path,
            'size' => Number::fileSize($transferred, maxPrecision: 1),
        ]);
    }

    private function isAccepted(Upload $upload, S3Settings $settings, ?MediaFile $mediaFile): bool
    {
        return $settings->arrConnectionIds->contains($upload->arr_connection_id)
            && ($mediaFile === null || $settings->profileIds->contains($this->resolveMediaProfile->forMediaFile($mediaFile)->profile?->id))
            && $this->checkUploadResolution->handle($settings, $upload->path, $mediaFile);
    }

    /**
     * @param  Collection<string, LocalFile>  $files
     * @param  Closure(): bool  $isInterrupted
     */
    private function storeFiles(Upload $upload, S3Storage $storage, Collection $files, Closure $isInterrupted): int
    {
        $missing = $files->reject(fn (LocalFile $file, string $key): bool => $this->isStored($upload, $key, $file));
        $toTransfer = $missing->reject(fn (LocalFile $file, string $key): bool => $this->reuseStoredCopy($upload, $storage, $key, $file));

        $upload->update(['size' => $toTransfer->sum(fn (LocalFile $file): int => $file->size)]);
        $transferred = 0;

        foreach ($toTransfer as $key => $file) {
            $this->transfer($upload, $storage, $key, $file, $this->progressRecorder($upload, $transferred, $isInterrupted));
            $transferred += $file->size;
        }

        if (! $this->isStillWanted($upload)) {
            throw new UploadInterrupted;
        }

        return $transferred;
    }

    private function ensureNameIsFree(Upload $upload): void
    {
        $other = Upload::query()
            ->where('service_connection_id', $upload->service_connection_id)
            ->where('object_key', $upload->object_key)
            ->where('stored_size', '>', 0)
            ->whereKeyNot($upload->id)
            ->first();

        if ($other !== null) {
            throw new UploadFailed("{$other->path} is already uploaded as {$upload->object_key}. Two libraries have a file with the same folder and name, so only one of them can be stored.");
        }
    }

    private function isStored(Upload $upload, string $key, LocalFile $file): bool
    {
        return $upload->storedObjects()->contains(fn (StoredObject $object): bool => $object->key === $key && $object->isCopyOf($file));
    }

    private function reuseStoredCopy(Upload $upload, S3Storage $storage, string $key, LocalFile $file): bool
    {
        $existing = $storage->find($key);
        $isOwn = $upload->storedObjects()->contains(fn (StoredObject $object): bool => $object->key === $key);

        if ($existing?->isCopyOf($file)) {
            $this->recordStored($upload, $existing);

            return true;
        }

        if ($existing !== null && ! $isOwn && ! $existing->isUploadedByCidarr()) {
            throw new UploadFailed("The storage already has a file named {$key} that Cidarr did not upload. Rename or delete that file first.");
        }

        $renamed = $upload->storedObjects()->first(fn (StoredObject $object): bool => $object->key !== $key && $object->isCopyOf($file));

        if ($renamed === null || $storage->find($renamed->key)?->isCopyOf($file) !== true) {
            return false;
        }

        $storage->copy($renamed->key, $key, $file->size);
        $this->recordStored($upload, new StoredObject($key, $file->size, $file->modifiedAt));

        return true;
    }

    /**
     * @param  Closure(int): void  $onProgress
     */
    private function transfer(Upload $upload, S3Storage $storage, string $key, LocalFile $file, Closure $onProgress): void
    {
        $unfinished = $upload->unfinishedUpload();

        if ($unfinished !== null && ! $unfinished->continues($file, $key)) {
            $this->abandonUnfinished($upload, $storage);
            $unfinished = null;
        }

        $stored = $storage->upload(
            $file,
            $key,
            $unfinished,
            onStarted: function (UnfinishedUpload $started) use ($upload): void {
                $upload->update(['unfinished' => $started->toArray()]);
            },
            onProgress: $onProgress,
            speedLimit: fn (): ?int => $this->speedLimitFor($upload),
        );

        $upload->update(['unfinished' => null]);
        $this->recordStored($upload, $stored);

        if (! $file->isUnchanged()) {
            throw new UploadFailed('The file changed while it was being uploaded.');
        }
    }

    private function speedLimitFor(Upload $upload): ?int
    {
        $limit = ServiceConnection::query()->find($upload->service_connection_id)?->s3Settings()->speedLimitBytes();

        if ($limit === null) {
            return null;
        }

        $running = Upload::query()
            ->where('service_connection_id', $upload->service_connection_id)
            ->where('status', UploadStatus::Uploading)
            ->count();

        return intdiv($limit, max(1, $running));
    }

    /**
     * @param  Closure(): bool  $isInterrupted
     * @return Closure(int): void
     */
    private function progressRecorder(Upload $upload, int $alreadyTransferred, Closure $isInterrupted): Closure
    {
        $recordedAt = Date::createFromTimestamp(0);
        $recordedBytes = null;

        return function (int $bytes) use ($upload, $alreadyTransferred, $isInterrupted, &$recordedAt, &$recordedBytes): void {
            if ($isInterrupted()) {
                throw new UploadInterrupted;
            }

            $seconds = $recordedAt->diffInMilliseconds(now()) / 1000;

            if ($seconds < self::PROGRESS_INTERVAL_SECONDS) {
                return;
            }

            if (! $this->isStillWanted($upload)) {
                throw new UploadInterrupted;
            }

            Upload::query()->whereKey($upload->id)->update([
                'bytes_done' => $alreadyTransferred + $bytes,
                'speed' => $recordedBytes !== null ? max(0, (int) (($bytes - $recordedBytes) / $seconds)) : null,
            ]);

            $recordedAt = now();
            $recordedBytes = $bytes;
        };
    }

    private function isStillWanted(Upload $upload): bool
    {
        $current = Upload::query()->with('serviceConnection')->find($upload->id);

        return $current !== null
            && $current->status === UploadStatus::Uploading
            && $current->path === $upload->path
            && ! $current->cancel_requested
            && $current->serviceConnection !== null
            && $current->serviceConnection->enabled
            && $current->serviceConnection->s3Settings()->uploadSchedule()->isOpen()
            && ! UploadSettings::current()->paused;
    }

    private function recordStored(Upload $upload, StoredObject $stored): void
    {
        $upload->recordStoredObjects($upload->storedObjects()
            ->reject(fn (StoredObject $object): bool => $object->key === $stored->key)
            ->push($stored));
    }

    /**
     * @param  Collection<int, string>  $wantedKeys
     */
    private function deleteOldObjects(Upload $upload, S3Storage $storage, Collection $wantedKeys): void
    {
        $upload->storedObjects()
            ->reject(fn (StoredObject $object): bool => $wantedKeys->contains($object->key))
            ->each(function (StoredObject $object) use ($upload, $storage): void {
                $storage->delete($object->key);
                $upload->recordStoredObjects($upload->storedObjects()->reject(fn (StoredObject $stored): bool => $stored->key === $object->key));
            });
    }

    private function abandonUnfinished(Upload $upload, S3Storage $storage): void
    {
        $unfinished = $upload->unfinishedUpload();

        if ($unfinished === null) {
            return;
        }

        $storage->abandon($unfinished);
        $upload->update(['unfinished' => null]);
    }

    private function release(Upload $upload, S3Storage $storage): void
    {
        $current = $upload->fresh();

        if ($current === null) {
            $this->abandonUnfinished($upload, $storage);

            return;
        }

        if ($current->status === UploadStatus::Uploading) {
            $current->update(['status' => UploadStatus::Queued, 'speed' => null, 'started_at' => null]);
        }
    }

    private function postpone(Upload $upload, AwsException $error, S3Settings $settings): void
    {
        $verb = $upload->is_removal ? 'delete' : 'add';
        $message = $this->explainS3Error->handle($settings, $error, $verb, File::basename($upload->path));
        $attempts = $upload->attempts + ($error->isConnectionError() ? 0 : 1);

        Log::warning("Could not {$verb} {$upload->fileName()}: {$message}", ['path' => $upload->path]);
        $upload->serviceConnection?->fresh()?->recordFailure($message);

        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->fail($upload, $message);

            return;
        }

        Upload::query()
            ->whereKey($upload->id)
            ->where('status', UploadStatus::Uploading)
            ->update(['status' => UploadStatus::Queued, 'attempts' => $attempts, 'speed' => null, 'queued_at' => now(), 'started_at' => null]);
    }

    private function fail(Upload $upload, string $error): void
    {
        Upload::query()
            ->whereKey($upload->id)
            ->where('status', UploadStatus::Uploading)
            ->update(['status' => UploadStatus::Failed, 'speed' => null, 'error' => $error, 'finished_at' => now()]);

        Log::warning("Failed uploading {$upload->fileName()}: {$error}", ['path' => $upload->path]);
    }

    /**
     * @return Collection<int, Throwable>
     */
    private function causesOf(Throwable $exception): Collection
    {
        $causes = collect();

        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $causes->push($cause);
        }

        return $causes;
    }
}

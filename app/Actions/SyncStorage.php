<?php

namespace App\Actions;

use App\Data\LocalFile;
use App\Data\StoredObject;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Enums\SyncScope;
use App\Enums\UploadStatus;
use App\Models\MediaFile;
use App\Models\ServiceConnection;
use App\Models\Upload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

final readonly class SyncStorage
{
    private const int CHUNK_SIZE = 500;

    public function __construct(private FindUploadFiles $findUploadFiles) {}

    /**
     * @return array{files: int, size: int, newFiles: int, newSize: int, removedFiles: int, storedSize: int, storageLimit: int|null}
     */
    public function preview(ServiceConnection $connection, SyncScope $scope): array
    {
        $matching = $this->matchingFiles($connection, $scope);
        $new = $this->newFiles($connection, $scope);

        return [
            'files' => (clone $matching)->count(),
            'size' => (int) $matching->sum('size'),
            'newFiles' => (clone $new)->count(),
            'newSize' => (int) $new->sum('size'),
            'removedFiles' => $this->removedFiles($connection)->count(),
            'storedSize' => (int) $connection->uploads()->sum('stored_size'),
            'storageLimit' => $connection->s3Settings()->storageLimitBytes(),
        ];
    }

    public function handle(ServiceConnection $connection, SyncScope $scope, bool $deleteRemoved): int
    {
        if ($deleteRemoved) {
            $this->removedFiles($connection)->chunk(self::CHUNK_SIZE)->each(fn (Collection $uploads) => Upload::query()
                ->whereKey($uploads->modelKeys())
                ->whereNot('status', UploadStatus::Uploading)
                ->update([
                    ...QueueUploads::queuedAttributes(Upload::REMOVAL_PRIORITY),
                    'is_removal' => true,
                ]));
        }

        $queued = 0;
        $attributes = QueueUploads::queuedAttributes(Upload::SYNC_PRIORITY);

        $this->newFiles($connection, $scope)->chunkById(self::CHUNK_SIZE, function (Collection $mediaFiles) use ($connection, $attributes, &$queued): void {
            Upload::query()->upsert(
                $mediaFiles->unique('path')->map(fn (MediaFile $mediaFile): array => [
                    ...$attributes,
                    'status' => UploadStatus::Queued->value,
                    'service_connection_id' => $connection->id,
                    'arr_connection_id' => $mediaFile->arr_connection_id,
                    'path' => $mediaFile->path,
                    'size' => $mediaFile->size,
                ])->values()->all(),
                ['service_connection_id', 'path'],
                ['arr_connection_id', 'size', ...collect($attributes)->keys()->all()],
            );

            $queued += $mediaFiles->count();
        });

        return $queued;
    }

    public function queueIncompleteUploads(ServiceConnection $connection): void
    {
        $settings = $connection->s3Settings();

        $connection->uploads()
            ->with('mediaFile')
            ->where('status', UploadStatus::Uploaded)
            ->chunkById(self::CHUNK_SIZE, fn (Collection $uploads) => $uploads
                ->filter(function (Upload $upload) use ($settings): bool {
                    $stored = $upload->storedObjects();
                    [$current, $missing] = $this->findUploadFiles->handle($upload, $settings)->partition(fn (LocalFile $file, string $key): bool => $stored
                        ->contains(fn (StoredObject $object): bool => $object->key === $key && $object->isCopyOf($file)));

                    if (! $current->contains('path', $upload->path)) {
                        return false;
                    }

                    return $missing->isNotEmpty() || ($settings->metadata
                        && $upload->mediaFile !== null
                        && $stored->doesntContain('key', $this->findUploadFiles->metadataKeyFor($upload, $settings)));
                })
                ->each(fn (Upload $upload) => $upload->update(QueueUploads::queuedAttributes(Upload::SYNC_PRIORITY))));
    }

    /**
     * @return Builder<MediaFile>
     */
    private function matchingFiles(ServiceConnection $connection, SyncScope $scope): Builder
    {
        $settings = $connection->s3Settings();
        $maxFrame = $settings->maxFrame();

        return MediaFile::managedQuery()
            ->where('status', MediaFileStatus::MatchesProfile)
            ->whereIn('profile_id', $settings->profileIds)
            ->whereIn('arr_connection_id', $settings->arrConnectionIds)
            ->when($maxFrame !== null, fn (Builder $query): Builder => $query
                ->whereRaw("max(json_extract(media_info, '$.video[0].width'), json_extract(media_info, '$.video[0].height')) <= ?", [$maxFrame['long'] ?? 0])
                ->whereRaw("min(json_extract(media_info, '$.video[0].width'), json_extract(media_info, '$.video[0].height')) <= ?", [$maxFrame['short'] ?? 0]))
            ->when($scope === SyncScope::Converted, fn (Builder $query): Builder => $query
                ->whereExists(fn (QueryBuilder $conversions): QueryBuilder => $conversions
                    ->from('conversions')
                    ->where('conversions.status', ConversionStatus::Done->value)
                    ->where(fn (QueryBuilder $file): QueryBuilder => $file
                        ->whereColumn('conversions.media_file_id', 'media_files.id')
                        ->orWhereColumn('conversions.output_path', 'media_files.path'))));
    }

    /**
     * @return Builder<MediaFile>
     */
    private function newFiles(ServiceConnection $connection, SyncScope $scope): Builder
    {
        return $this->matchingFiles($connection, $scope)
            ->whereNotExists(fn (QueryBuilder $uploads): QueryBuilder => $uploads
                ->from('uploads')
                ->where('uploads.service_connection_id', $connection->id)
                ->whereColumn('uploads.path', 'media_files.path')
                ->where('uploads.is_removal', false)
                ->where('uploads.cancel_requested', false)
                ->where(fn (QueryBuilder $state): QueryBuilder => $state
                    ->whereIn('uploads.status', collect(UploadStatus::active())->map->value)
                    ->orWhere(fn (QueryBuilder $stored): QueryBuilder => $stored
                        ->where('uploads.status', UploadStatus::Uploaded->value)
                        ->whereColumn('uploads.file_size', 'media_files.file_size')
                        ->whereColumn('uploads.file_mtime', 'media_files.file_mtime'))));
    }

    /**
     * @return EloquentCollection<int, Upload>
     */
    private function removedFiles(ServiceConnection $connection): EloquentCollection
    {
        return Upload::query()
            ->where('service_connection_id', $connection->id)
            ->where('stored_size', '>', 0)
            ->where('is_removal', false)
            ->whereNot('status', UploadStatus::Uploading)
            ->whereNotExists(fn (QueryBuilder $mediaFiles): QueryBuilder => $mediaFiles
                ->from('media_files')
                ->whereColumn('media_files.path', 'uploads.path'))
            ->whereHas('arrConnection', fn (Builder $arrConnections): Builder => $arrConnections
                ->whereNotNull('last_synced_at')
                ->whereColumn('last_synced_at', '>', 'uploads.updated_at'))
            ->get()
            ->filter(fn (Upload $upload): bool => $this->isLibraryOnline($upload));
    }

    private function isLibraryOnline(Upload $upload): bool
    {
        if (File::exists($upload->path)) {
            return true;
        }

        $rootFolder = $this->findUploadFiles->rootFolderOf($upload);

        return $rootFolder !== null && File::isDirectory($rootFolder) && ! File::isEmptyDirectory($rootFolder);
    }
}

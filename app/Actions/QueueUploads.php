<?php

namespace App\Actions;

use App\Data\LocalFile;
use App\Data\S3Settings;
use App\Data\StoredObject;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Enums\UploadStatus;
use App\Enums\UploadTrigger;
use App\Exceptions\ProbeFailed;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\MediaFile;
use App\Models\ServiceConnection;
use App\Models\Upload;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

final readonly class QueueUploads
{
    public function __construct(private AnalyseMediaFile $analyseMediaFile) {}

    public function forNewLibraryFile(MediaFile $mediaFile): void
    {
        $isConverted = Conversion::query()
            ->where('status', ConversionStatus::Done)
            ->where('output_path', $mediaFile->path)
            ->exists();

        $this->forReadyFile(
            $mediaFile->path,
            $mediaFile->arr_connection_id,
            $mediaFile->profile_id,
            $isConverted ? UploadTrigger::Conversion : UploadTrigger::Import,
        );
    }

    public function forReadyFile(string $path, ?int $arrConnectionId, ?int $profileId, UploadTrigger $trigger): void
    {
        $connections = ServiceConnection::query()->where('enabled', true)->get();

        if ($connections->isEmpty()) {
            return;
        }

        $mediaFile = MediaFile::query()->where('path', $path)->where('arr_connection_id', $arrConnectionId)->first();
        $file = LocalFile::at($path);

        if ($file === null || ($mediaFile !== null && ($mediaFile->status !== MediaFileStatus::DirectPlay || $mediaFile->isUnmanaged()))) {
            return;
        }

        foreach ($connections as $connection) {
            $settings = $connection->s3Settings();

            if (! $settings->arrConnectionIds->contains($arrConnectionId) || ! $settings->profileIds->contains($profileId) || ! $this->fits($settings, $path, $mediaFile)) {
                continue;
            }

            $upload = $connection->uploads()->where('path', $path)->first();
            $hasStoredCopy = $upload?->hasStoredCopy() ?? false;

            if (! $connection->getAttribute(($hasStoredCopy ? UploadTrigger::Upgrade : $trigger)->value)) {
                continue;
            }

            if ($upload !== null && ($this->isStored($upload, $file) || $this->isBeingUploaded($upload, $file))) {
                continue;
            }

            $connection->uploads()->updateOrCreate(['path' => $path], [
                ...self::queuedAttributes(Upload::EVENT_PRIORITY),
                'arr_connection_id' => $arrConnectionId,
                'size' => $file->size,
            ]);
        }
    }

    public function forConvertedFile(string $previousPath, string $path, ?int $arrConnectionId, ?int $profileId): void
    {
        if ($previousPath !== $path) {
            $this->uploadsOf(collect([$previousPath]))->each(fn (Upload $upload) => $this->move($upload, $path));
        }

        $this->forReadyFile($path, $arrConnectionId, $profileId, UploadTrigger::Conversion);
    }

    /**
     * @param  Collection<int, string>  $previousPaths
     */
    public function forReplacedFiles(Collection $previousPaths, string $path): void
    {
        $this->uploadsOf($previousPaths)->each(function (Upload $upload) use ($path): void {
            $upload->withdraw();

            if ($upload->exists && $upload->hasStoredCopy()) {
                $this->move($upload, $path);
            }
        });
    }

    public function forRenamedFile(string $previousPath, string $path): void
    {
        if ($previousPath === $path) {
            return;
        }

        $this->uploadsOf(collect([$previousPath]))->each(function (Upload $upload) use ($path): void {
            $renamed = $this->move($upload, $path);

            if ($renamed->status === UploadStatus::Uploaded && $renamed->serviceConnection?->enabled && $renamed->serviceConnection->on_rename) {
                $renamed->update(self::queuedAttributes(Upload::EVENT_PRIORITY));
            }
        });
    }

    /**
     * @param  Collection<int, string>  $paths
     */
    public function forDeletedFiles(Collection $paths): void
    {
        $this->uploadsOf($paths)->each(function (Upload $upload): void {
            if ($upload->hasStoredCopy() && $upload->serviceConnection?->enabled && $upload->serviceConnection->on_delete) {
                $upload->update([...self::queuedAttributes(Upload::REMOVAL_PRIORITY), 'is_removal' => true]);

                return;
            }

            $upload->withdraw();
        });
    }

    public function adoptUploads(ArrConnection $arrConnection): void
    {
        Upload::query()
            ->whereNull('arr_connection_id')
            ->whereIn('path', MediaFile::query()->where('arr_connection_id', $arrConnection->id)->select('path'))
            ->update(['arr_connection_id' => $arrConnection->id]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function queuedAttributes(int $priority): array
    {
        return [
            'status' => UploadStatus::Queued,
            'is_removal' => false,
            'cancel_requested' => false,
            'priority' => $priority,
            'attempts' => 0,
            'bytes_done' => 0,
            'speed' => null,
            'error' => null,
            'queued_at' => now(),
            'started_at' => null,
        ];
    }

    private function isStored(Upload $upload, LocalFile $file): bool
    {
        return $upload->status === UploadStatus::Uploaded
            && $upload->file_size === $file->size
            && $upload->file_mtime === $file->modifiedAt;
    }

    private function isBeingUploaded(Upload $upload, LocalFile $file): bool
    {
        return $upload->status === UploadStatus::Uploading
            && ! $upload->is_removal
            && ! $upload->cancel_requested
            && $upload->started_at !== null
            && $file->modifiedAt < $upload->started_at->getTimestamp();
    }

    private function fits(S3Settings $settings, string $path, ?MediaFile $mediaFile): bool
    {
        $maxFrame = $settings->maxFrame();

        if ($maxFrame === null) {
            return true;
        }

        try {
            $width = data_get($mediaFile?->media_info, 'video.0.width');
            $height = data_get($mediaFile?->media_info, 'video.0.height');

            if (! is_int($width) || ! is_int($height)) {
                $video = $this->analyseMediaFile->handle($path)->primaryVideo();
                [$width, $height] = [$video->width ?? 0, $video->height ?? 0];
            }
        } catch (ProbeFailed) {
            return false;
        }

        return max($width, $height) <= $maxFrame['long'] && min($width, $height) <= $maxFrame['short'];
    }

    private function move(Upload $upload, string $path): Upload
    {
        $existing = Upload::query()
            ->where('service_connection_id', $upload->service_connection_id)
            ->where('path', $path)
            ->whereKeyNot($upload->id)
            ->first();

        if ($existing !== null) {
            $existing->recordStoredObjects($existing->storedObjects()
                ->concat($upload->storedObjects())
                ->unique(fn (StoredObject $object): string => $object->key)
                ->values());
            $upload->recordStoredObjects(collect());
            $upload->withdraw();

            return $existing;
        }

        $upload->update([
            'path' => $path,
            'status' => $upload->status === UploadStatus::Uploading ? UploadStatus::Queued : $upload->status,
        ]);

        return $upload;
    }

    /**
     * @param  Collection<int, string>  $paths
     * @return EloquentCollection<int, Upload>
     */
    private function uploadsOf(Collection $paths): EloquentCollection
    {
        return Upload::query()->with('serviceConnection')->whereIn('path', $paths->all())->get();
    }
}

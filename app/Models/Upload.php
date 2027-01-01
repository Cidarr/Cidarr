<?php

namespace App\Models;

use App\Data\StoredObject;
use App\Data\UnfinishedUpload;
use App\Enums\UploadStatus;
use Database\Factories\UploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * @property int $id
 * @property int $service_connection_id
 * @property int|null $arr_connection_id
 * @property string $path
 * @property UploadStatus $status
 * @property bool $is_removal
 * @property bool $cancel_requested
 * @property int $priority
 * @property int $attempts
 * @property string|null $object_key
 * @property array<int, array{key: string, size: int, modified_at: int|null}>|null $objects
 * @property int $stored_size
 * @property int|null $file_size
 * @property int|null $file_mtime
 * @property int|null $size
 * @property int $bytes_done
 * @property int|null $speed
 * @property array{key: string, upload_id: string, size: int, modified_at: int, part_size: int}|null $unfinished
 * @property string|null $error
 * @property Carbon|null $queued_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['service_connection_id', 'arr_connection_id', 'path', 'status', 'is_removal', 'cancel_requested', 'priority', 'attempts', 'object_key', 'objects', 'stored_size', 'file_size', 'file_mtime', 'size', 'bytes_done', 'speed', 'unfinished', 'error', 'queued_at', 'started_at', 'finished_at'])]
class Upload extends Model
{
    /** @use HasFactory<UploadFactory> */
    use HasFactory;

    public const int SYNC_PRIORITY = 0;

    public const int EVENT_PRIORITY = 1;

    public const int REMOVAL_PRIORITY = 2;

    /**
     * @return BelongsTo<ServiceConnection, $this>
     */
    public function serviceConnection(): BelongsTo
    {
        return $this->belongsTo(ServiceConnection::class);
    }

    /**
     * @return BelongsTo<ArrConnection, $this>
     */
    public function arrConnection(): BelongsTo
    {
        return $this->belongsTo(ArrConnection::class);
    }

    /**
     * @return BelongsTo<MediaFile, $this>
     */
    public function mediaFile(): BelongsTo
    {
        return $this->belongsTo(MediaFile::class, 'path', 'path');
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function inQueueOrder(Builder $query): void
    {
        $query->orderByDesc('priority')->orderBy('queued_at')->orderBy('id');
    }

    public function fileName(): string
    {
        return File::basename($this->path);
    }

    /**
     * @return Collection<int, StoredObject>
     */
    public function storedObjects(): Collection
    {
        return collect($this->objects)->map(fn (array $object): StoredObject => StoredObject::fromArray($object))->values();
    }

    /**
     * @param  Collection<int, StoredObject>  $objects
     */
    public function recordStoredObjects(Collection $objects): void
    {
        $this->update([
            'objects' => $objects->map(fn (StoredObject $object): array => $object->toArray())->values()->all(),
            'stored_size' => $objects->sum(fn (StoredObject $object): int => $object->size),
        ]);
    }

    public function hasStoredCopy(): bool
    {
        return $this->storedObjects()->isNotEmpty();
    }

    public function unfinishedUpload(): ?UnfinishedUpload
    {
        return $this->unfinished !== null ? UnfinishedUpload::fromArray($this->unfinished) : null;
    }

    public function withdraw(): void
    {
        DB::transaction(function (): void {
            if ($this->fresh() === null) {
                $this->exists = false;

                return;
            }

            $this->refresh();

            if ($this->status === UploadStatus::Uploading) {
                $this->update(['cancel_requested' => true]);

                return;
            }

            if ($this->unfinished !== null) {
                $this->update(['cancel_requested' => true, 'status' => UploadStatus::Queued]);

                return;
            }

            $this->leaveQueue();
        });
    }

    public function leaveQueue(): void
    {
        if (! $this->hasStoredCopy()) {
            $this->delete();

            return;
        }

        $this->update([
            'status' => UploadStatus::Uploaded,
            'is_removal' => false,
            'cancel_requested' => false,
            'speed' => null,
            'unfinished' => null,
            'error' => null,
        ]);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => UploadStatus::class,
            'is_removal' => 'boolean',
            'cancel_requested' => 'boolean',
            'priority' => 'integer',
            'attempts' => 'integer',
            'objects' => 'array',
            'stored_size' => 'integer',
            'file_size' => 'integer',
            'file_mtime' => 'integer',
            'size' => 'integer',
            'bytes_done' => 'integer',
            'speed' => 'integer',
            'unfinished' => 'array',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}

<?php

namespace App\Models;

use App\Actions\MapArrPath;
use App\Enums\ConversionStatus;
use App\Enums\ConversionWorkType;
use App\Enums\MediaFileStatus;
use App\Enums\QueueOrder;
use Database\Factories\ConversionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/**
 * @property int $id
 * @property int|null $arr_connection_id
 * @property int|null $arr_entity_id
 * @property int|null $media_file_id
 * @property string $path
 * @property string|null $arr_path
 * @property ConversionStatus $status
 * @property string|null $phase_detail
 * @property array<int, string>|null $steps
 * @property array<int, array{area: string, label: string, passed: bool, detail: string}>|null $checks
 * @property string|null $command
 * @property string|null $ffmpeg_output
 * @property float|null $duration
 * @property float|null $seconds_done
 * @property float|null $speed
 * @property int|null $size_before
 * @property int|null $size_after
 * @property bool $cancel_requested
 * @property bool $force_reencode
 * @property bool $is_import
 * @property int $priority
 * @property bool $convert_now
 * @property string|null $output_path
 * @property string|null $recycled_path
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $paused_at
 * @property int $paused_seconds
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['arr_connection_id', 'arr_entity_id', 'media_file_id', 'path', 'arr_path', 'status', 'phase_detail', 'steps', 'checks', 'command', 'ffmpeg_output', 'duration', 'seconds_done', 'speed', 'size_before', 'size_after', 'cancel_requested', 'force_reencode', 'is_import', 'priority', 'convert_now', 'output_path', 'recycled_path', 'error', 'started_at', 'paused_at', 'paused_seconds', 'finished_at'])]
class Conversion extends Model
{
    /** @use HasFactory<ConversionFactory> */
    use HasFactory;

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
        return $this->belongsTo(MediaFile::class);
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function inQueueOrder(Builder $query): void
    {
        $query->orderByDesc('priority')
            ->when(QueueOrder::current() === QueueOrder::NewImportsFirst, fn (Builder $query): Builder => $query
                ->orderByDesc('is_import')
                ->orderByRaw('case when is_import then created_at end desc'))
            ->orderBy('id');
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function withoutVideoEncode(Builder $query): void
    {
        $query->where('force_reencode', false)
            ->whereHas('mediaFile', fn (Builder $query): Builder => $query
                ->where('status', MediaFileStatus::NeedsWork)
                ->whereNotLike('planned_steps', '%"Encode video %'));
    }

    public function reencodesVideo(): bool
    {
        return ConversionWorkType::fromConversion($this) === ConversionWorkType::Video;
    }

    public function secondsLeft(): ?float
    {
        if ($this->duration === null || $this->seconds_done === null || ! $this->speed) {
            return null;
        }

        return max(0.0, $this->duration - $this->seconds_done) / $this->speed;
    }

    public function totalPausedSeconds(): float
    {
        return $this->paused_seconds + ($this->paused_at?->diffInSeconds(now()) ?? 0.0);
    }

    public function elapsedSeconds(): ?int
    {
        if ($this->started_at === null || $this->finished_at === null) {
            return null;
        }

        return (int) max(0, $this->started_at->diffInSeconds($this->finished_at) - $this->paused_seconds);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function finish(ConversionStatus $status, ?string $error = null, array $attributes = []): void
    {
        $this->update([
            ...$attributes,
            'status' => $status,
            'phase_detail' => null,
            'paused_at' => null,
            'error' => $error,
            'finished_at' => now(),
        ]);
    }

    public function mappedPath(): string
    {
        if ($this->arr_path === null || $this->arrConnection === null) {
            return $this->path;
        }

        return (new MapArrPath)->toLocal($this->arrConnection, $this->arr_path);
    }

    public function fileName(): string
    {
        return File::basename($this->path);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ConversionStatus::class,
            'steps' => 'array',
            'checks' => 'array',
            'duration' => 'float',
            'seconds_done' => 'float',
            'speed' => 'float',
            'size_before' => 'integer',
            'size_after' => 'integer',
            'cancel_requested' => 'boolean',
            'force_reencode' => 'boolean',
            'is_import' => 'boolean',
            'priority' => 'integer',
            'convert_now' => 'boolean',
            'started_at' => 'datetime',
            'paused_at' => 'datetime',
            'paused_seconds' => 'integer',
            'finished_at' => 'datetime',
        ];
    }
}

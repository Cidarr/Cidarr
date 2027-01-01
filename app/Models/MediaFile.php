<?php

namespace App\Models;

use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use Database\Factories\MediaFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/**
 * @property int $id
 * @property int $arr_connection_id
 * @property int $arr_file_id
 * @property string $arr_path
 * @property string $path
 * @property string|null $quality
 * @property int|null $size
 * @property int|null $file_size
 * @property int|null $file_mtime
 * @property MediaFileStatus $status
 * @property int|null $profile_id
 * @property string|null $profile_rules_hash
 * @property array<string, mixed>|null $media_info
 * @property array<int, array{area: string, label: string, passed: bool, detail: string}>|null $checks
 * @property array<int, string>|null $planned_steps
 * @property string|null $error
 * @property Carbon|null $analysed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'arr_connection_id',
    'arr_file_id',
    'arr_path',
    'path',
    'quality',
    'size',
    'file_size',
    'file_mtime',
    'status',
    'profile_id',
    'profile_rules_hash',
    'media_info',
    'checks',
    'planned_steps',
    'error',
    'analysed_at',
])]
class MediaFile extends Model
{
    /** @use HasFactory<MediaFileFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<ArrConnection, $this>
     */
    public function arrConnection(): BelongsTo
    {
        return $this->belongsTo(ArrConnection::class);
    }

    /**
     * @return BelongsTo<Profile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    /**
     * @return HasOne<Movie, $this>
     */
    public function movie(): HasOne
    {
        return $this->hasOne(Movie::class);
    }

    /**
     * @return HasMany<Episode, $this>
     */
    public function episodes(): HasMany
    {
        return $this->hasMany(Episode::class);
    }

    /**
     * @return HasMany<Conversion, $this>
     */
    public function conversions(): HasMany
    {
        return $this->hasMany(Conversion::class)->latest('id');
    }

    public function url(): ?string
    {
        if ($this->movie !== null) {
            return route('movies.show', $this->movie, absolute: false);
        }

        $episode = $this->episodes->first();

        return $episode !== null
            ? route('series.episodes.show', ['series' => $episode->series_id, 'episode' => $episode->id], absolute: false)
            : null;
    }

    public function fileName(): string
    {
        return File::basename($this->path);
    }

    public function isUnmanaged(): bool
    {
        if ($this->movie !== null) {
            return ! $this->movie->managed;
        }

        return $this->episodes->isNotEmpty()
            && $this->episodes->every(fn (Episode $episode): bool => ! $episode->managed || ! $episode->series?->managed);
    }

    /**
     * @return Builder<self>
     */
    public static function managedQuery(): Builder
    {
        return self::query()
            ->where(function (Builder $query): void {
                $query
                    ->whereHas('movie', fn (Builder $movies): Builder => $movies->where('managed', true))
                    ->orWhereHas('episodes', fn (Builder $episodes): Builder => $episodes
                        ->where('managed', true)
                        ->whereHas('series', fn (Builder $series): Builder => $series->where('managed', true)));
            });
    }

    /**
     * @return Builder<self>
     */
    public static function managedNeedsWorkQuery(): Builder
    {
        return self::managedQuery()
            ->where('media_files.status', MediaFileStatus::NeedsWork->value);
    }

    /**
     * @return Builder<self>
     */
    public static function managedQueueableNeedsWorkQuery(): Builder
    {
        return self::managedNeedsWorkQuery()
            ->whereDoesntHave('conversions', fn (Builder $conversions): Builder => $conversions
                ->whereIn('status', ConversionStatus::active()));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arr_file_id' => 'integer',
            'size' => 'integer',
            'file_size' => 'integer',
            'file_mtime' => 'integer',
            'status' => MediaFileStatus::class,
            'media_info' => 'array',
            'checks' => 'array',
            'planned_steps' => 'array',
            'analysed_at' => 'datetime',
        ];
    }
}

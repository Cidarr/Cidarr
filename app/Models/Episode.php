<?php

namespace App\Models;

use Database\Factories\EpisodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $series_id
 * @property int $arr_id
 * @property int|null $media_file_id
 * @property int $season_number
 * @property int $episode_number
 * @property string|null $title
 * @property string|null $overview
 * @property Carbon|null $air_date_utc
 * @property bool $arr_monitored
 * @property bool $managed
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'series_id',
    'arr_id',
    'media_file_id',
    'season_number',
    'episode_number',
    'title',
    'overview',
    'air_date_utc',
    'arr_monitored',
    'managed',
])]
class Episode extends Model
{
    /** @use HasFactory<EpisodeFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Series, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class);
    }

    /**
     * @return BelongsTo<MediaFile, $this>
     */
    public function mediaFile(): BelongsTo
    {
        return $this->belongsTo(MediaFile::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arr_id' => 'integer',
            'season_number' => 'integer',
            'episode_number' => 'integer',
            'air_date_utc' => 'datetime',
            'arr_monitored' => 'boolean',
            'managed' => 'boolean',
        ];
    }
}

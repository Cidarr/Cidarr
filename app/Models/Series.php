<?php

namespace App\Models;

use Database\Factories\SeriesFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $arr_connection_id
 * @property int $arr_id
 * @property int|null $profile_id
 * @property string $title
 * @property string $sort_title
 * @property int|null $year
 * @property string|null $network
 * @property string|null $status
 * @property string|null $series_type
 * @property string|null $overview
 * @property int|null $tvdb_id
 * @property string|null $imdb_id
 * @property string|null $title_slug
 * @property string|null $poster_url
 * @property string|null $path
 * @property string|null $root_folder_path
 * @property bool $arr_monitored
 * @property array<int, string>|null $arr_tags
 * @property bool $managed
 * @property Carbon|null $added_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Table('series')]
#[Fillable([
    'arr_connection_id',
    'arr_id',
    'profile_id',
    'title',
    'sort_title',
    'year',
    'network',
    'status',
    'series_type',
    'overview',
    'tvdb_id',
    'imdb_id',
    'title_slug',
    'poster_url',
    'path',
    'root_folder_path',
    'arr_monitored',
    'arr_tags',
    'managed',
    'added_at',
])]
class Series extends Model
{
    /** @use HasFactory<SeriesFactory> */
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
     * @return HasMany<Episode, $this>
     */
    public function episodes(): HasMany
    {
        return $this->hasMany(Episode::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arr_id' => 'integer',
            'year' => 'integer',
            'tvdb_id' => 'integer',
            'arr_monitored' => 'boolean',
            'arr_tags' => 'array',
            'managed' => 'boolean',
            'added_at' => 'datetime',
        ];
    }
}

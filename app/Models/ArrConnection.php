<?php

namespace App\Models;

use App\Actions\CheckSystemHealth;
use App\Enums\ArrType;
use App\Http\Integrations\Arr\ArrConnector;
use Database\Factories\ArrConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property ArrType $type
 * @property string $name
 * @property string $url
 * @property string|null $cidarr_url
 * @property string $api_key
 * @property string|null $api_version
 * @property bool $enabled
 * @property Carbon|null $syncing_at
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['type', 'name', 'url', 'cidarr_url', 'api_key', 'api_version', 'enabled', 'syncing_at', 'last_synced_at'])]
#[Hidden(['api_key'])]
class ArrConnection extends Model
{
    /** @use HasFactory<ArrConnectionFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::deleted(fn (ArrConnection $connection) => CheckSystemHealth::forgetArrChecks($connection->id));
    }

    public function connector(): ArrConnector
    {
        return new ArrConnector($this->url, $this->api_key);
    }

    /**
     * @return HasMany<ArrPathMapping, $this>
     */
    public function pathMappings(): HasMany
    {
        return $this->hasMany(ArrPathMapping::class)->orderBy('remote_path');
    }

    /**
     * @return HasMany<MediaFile, $this>
     */
    public function mediaFiles(): HasMany
    {
        return $this->hasMany(MediaFile::class);
    }

    /**
     * @return HasMany<Movie, $this>
     */
    public function movies(): HasMany
    {
        return $this->hasMany(Movie::class);
    }

    /**
     * @return HasMany<Series, $this>
     */
    public function series(): HasMany
    {
        return $this->hasMany(Series::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ArrType::class,
            'api_key' => 'encrypted',
            'enabled' => 'boolean',
            'syncing_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }
}

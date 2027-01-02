<?php

namespace App\Models;

use App\Data\MediaServerSettings;
use App\Data\S3Settings;
use App\Enums\ServiceConnectionType;
use App\Enums\UploadStatus;
use App\Support\MediaServer;
use Database\Factories\ServiceConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property ServiceConnectionType $type
 * @property string $name
 * @property bool $enabled
 * @property bool $on_import
 * @property bool $on_conversion
 * @property bool $on_upgrade
 * @property bool $on_rename
 * @property bool $on_delete
 * @property array<string, mixed> $settings
 * @property string|null $error
 * @property int $escalation_level
 * @property Carbon|null $disabled_till
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['type', 'name', 'enabled', 'on_import', 'on_conversion', 'on_upgrade', 'on_rename', 'on_delete', 'settings', 'error', 'escalation_level', 'disabled_till'])]
#[Hidden(['settings'])]
class ServiceConnection extends Model
{
    /** @use HasFactory<ServiceConnectionFactory> */
    use HasFactory;

    public const array TRIGGERS = ['on_import', 'on_conversion', 'on_upgrade', 'on_rename', 'on_delete'];

    private const array RETRY_MINUTES = [1, 5, 15, 30, 60];

    /**
     * @return HasMany<Upload, $this>
     */
    public function uploads(): HasMany
    {
        return $this->hasMany(Upload::class);
    }

    /**
     * @param  array<int, int>  $startingUploadIds
     */
    public function hasRoomFor(Upload $upload, array $startingUploadIds = []): bool
    {
        $limit = $this->s3Settings()->storageLimitBytes();

        if ($limit === null || $upload->is_removal) {
            return true;
        }

        $storedByOthers = $this->uploads()->whereKeyNot($upload->id)->sum('stored_size');
        $incoming = $this->uploads()
            ->whereKeyNot($upload->id)
            ->where(fn (Builder $query): Builder => $query->where('status', UploadStatus::Uploading)->orWhere(fn (Builder $starting): Builder => $starting->where('status', UploadStatus::Queued)->whereKey($startingUploadIds)))
            ->where('is_removal', false)
            ->sum('size');

        return $storedByOthers + $incoming + ($upload->size ?? 0) <= $limit;
    }

    public function isWaitingToRetry(): bool
    {
        return $this->disabled_till?->isFuture() ?? false;
    }

    public function recordFailure(string $error): void
    {
        if ($this->isWaitingToRetry()) {
            return;
        }

        $minutes = self::RETRY_MINUTES[min($this->escalation_level, count(self::RETRY_MINUTES) - 1)];

        $this->update([
            'error' => $error,
            'escalation_level' => $this->escalation_level + 1,
            'disabled_till' => now()->addMinutes($minutes),
        ]);
    }

    public function forgetFailure(): void
    {
        $this->update(['error' => null, 'escalation_level' => 0, 'disabled_till' => null]);
    }

    public function s3Settings(): S3Settings
    {
        return S3Settings::fromArray($this->settings);
    }

    public function mediaServerSettings(): MediaServerSettings
    {
        return MediaServerSettings::fromArray($this->settings);
    }

    public function mediaServer(): MediaServer
    {
        return new MediaServer($this->type, $this->mediaServerSettings());
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onlineStorage(Builder $query): void
    {
        $query->where('type', ServiceConnectionType::S3);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function mediaServers(Builder $query): void
    {
        $query->whereIn('type', ServiceConnectionType::mediaServers());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ServiceConnectionType::class,
            'enabled' => 'boolean',
            ...collect(self::TRIGGERS)->mapWithKeys(fn (string $trigger): array => [$trigger => 'boolean'])->all(),
            'settings' => 'encrypted:array',
            'escalation_level' => 'integer',
            'disabled_till' => 'datetime',
        ];
    }
}

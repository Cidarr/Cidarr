<?php

namespace App\Models;

use App\Data\PlaybackProfile;
use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $name
 * @property string|null $builtin_key
 * @property bool $is_default
 * @property int|null $max_long_side
 * @property int|null $max_short_side
 * @property float|null $max_frame_rate
 * @property string $video_preset
 * @property int $video_crf
 * @property bool $limit_max_bitrate
 * @property array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}> $bitrate_ladder
 * @property int $stereo_bitrate
 * @property int $surround_bitrate
 * @property array<int, string>|null $arr_tags
 * @property string $rules_hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'builtin_key',
    'is_default',
    'max_long_side',
    'max_short_side',
    'max_frame_rate',
    'video_preset',
    'video_crf',
    'limit_max_bitrate',
    'bitrate_ladder',
    'stereo_bitrate',
    'surround_bitrate',
    'arr_tags',
    'rules_hash',
])]
class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory;

    public const string BUILTIN_UNIVERSAL = 'universal';

    protected static function booted(): void
    {
        static::saving(function (self $profile): void {
            $profile->arr_tags = self::normalizeTags($profile->arr_tags);
            $profile->rules_hash = self::computeRulesHash($profile->rulesPayload());
        });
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
     * @param  array<int, mixed>|string|null  $tags
     * @return array<int, string>
     */
    public static function normalizeTags(array|string|null $tags): array
    {
        if ($tags === null) {
            return [];
        }

        $items = is_string($tags) ? Str::of($tags)->explode(',') : collect($tags);

        return $items
            ->map(fn (mixed $tag): string => is_string($tag) ? Str::lower(Str::trim($tag)) : '')
            ->filter(fn (string $tag): bool => $tag !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public static function defaultModel(): ?self
    {
        return self::query()
            ->where('is_default', true)
            ->first()
            ?? self::query()->orderBy('id')->first();
    }

    /**
     * @return array<string, array{
     *     name: string,
     *     builtin_key: string,
     *     max_long_side: int|null,
     *     max_short_side: int|null,
     *     max_frame_rate: float|null,
     *     video_preset: string,
     *     video_crf: int,
     *     limit_max_bitrate: bool,
     *     bitrate_ladder: array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>,
     *     stereo_bitrate: int,
     *     surround_bitrate: int
     * }>
     */
    public static function builtinDefinitions(): array
    {
        $universal = PlaybackProfile::universal();

        return [
            self::BUILTIN_UNIVERSAL => [
                'name' => $universal->name,
                'builtin_key' => self::BUILTIN_UNIVERSAL,
                'max_long_side' => $universal->maxLongSide,
                'max_short_side' => $universal->maxShortSide,
                'max_frame_rate' => $universal->maxFrameRate,
                'video_preset' => $universal->videoPreset,
                'video_crf' => $universal->videoCrf,
                'limit_max_bitrate' => $universal->limitMaxBitrate,
                'bitrate_ladder' => $universal->bitrateLadder,
                'stereo_bitrate' => $universal->stereoBitrate,
                'surround_bitrate' => $universal->surroundBitrate,
            ],
        ];
    }

    public static function defaultPlaybackProfile(): PlaybackProfile
    {
        return self::defaultModel()?->toPlaybackProfile() ?? PlaybackProfile::universal();
    }

    public static function resolvePlaybackProfile(?string $identifier = null): ?PlaybackProfile
    {
        if ($identifier === null || Str::trim($identifier) === '') {
            return self::defaultPlaybackProfile();
        }

        $needle = Str::lower(Str::trim($identifier));

        $profile = self::query()
            ->whereRaw('LOWER(name) = ?', [$needle])
            ->orWhereRaw('LOWER(builtin_key) = ?', [$needle])
            ->first();

        return $profile?->toPlaybackProfile();
    }

    /**
     * @param  array{
     *     max_long_side: int|null,
     *     max_short_side: int|null,
     *     max_frame_rate: float|null,
     *     video_preset: string,
     *     video_crf: int,
     *     limit_max_bitrate: bool,
     *     bitrate_ladder: array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>,
     *     stereo_bitrate: int,
     *     surround_bitrate: int
     * }  $rules
     */
    public static function computeRulesHash(array $rules): string
    {
        $maxLevel = PlaybackProfile::recommendedMaxLevel(
            $rules['max_long_side'],
            $rules['max_short_side'],
            $rules['max_frame_rate'],
        );

        return hash('sha256', json_encode([
            'max_long_side' => $rules['max_long_side'],
            'max_short_side' => $rules['max_short_side'],
            'max_frame_rate' => $rules['max_frame_rate'] !== null ? round((float) $rules['max_frame_rate'], 3) : null,
            'max_level' => $maxLevel,
            'video_preset' => $rules['video_preset'],
            'video_crf' => (int) $rules['video_crf'],
            'limit_max_bitrate' => (bool) $rules['limit_max_bitrate'],
            'bitrate_ladder' => $rules['limit_max_bitrate'] ? $rules['bitrate_ladder'] : null,
            'stereo_bitrate' => (int) $rules['stereo_bitrate'],
            'surround_bitrate' => (int) $rules['surround_bitrate'],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>
     */
    public static function ladderFromLimits(int $uhd, int $fhd, int $hd, int $sd): array
    {
        return [
            ['aboveWidth' => 1920, 'aboveHeight' => 1080, 'maxBitrate' => $uhd, 'level' => 51],
            ['aboveWidth' => 1280, 'aboveHeight' => 720, 'maxBitrate' => $fhd, 'level' => 40],
            ['aboveWidth' => 720, 'aboveHeight' => 576, 'maxBitrate' => $hd, 'level' => 31],
            ['aboveWidth' => 0, 'aboveHeight' => 0, 'maxBitrate' => $sd, 'level' => 30],
        ];
    }

    public static function restoreBuiltIns(): int
    {
        return DB::transaction(function (): int {
            $restored = 0;
            $hasDefault = self::query()->where('is_default', true)->exists();

            foreach (self::builtinDefinitions() as $key => $defaults) {
                $existing = self::query()->where('builtin_key', $key)->first();

                if ($existing !== null) {
                    if ($existing->isCustomized()) {
                        $existing->resetToDefaults();
                        $restored++;
                    }

                    continue;
                }

                $makeDefault = ! $hasDefault && $key === self::BUILTIN_UNIVERSAL;

                self::query()->create([
                    ...$defaults,
                    'name' => self::availableBuiltInName($defaults['name']),
                    'is_default' => $makeDefault,
                ]);

                if ($makeDefault) {
                    $hasDefault = true;
                }

                $restored++;
            }

            return $restored;
        });
    }

    public static function hasBuiltInDrift(): bool
    {
        $definitions = self::builtinDefinitions();
        $existing = self::query()
            ->whereIn('builtin_key', array_keys($definitions))
            ->get()
            ->keyBy('builtin_key');

        foreach (array_keys($definitions) as $key) {
            $profile = $existing->get($key);

            if ($profile === null || $profile->isCustomized()) {
                return true;
            }
        }

        return false;
    }

    public function isBuiltIn(): bool
    {
        return $this->builtin_key !== null && array_key_exists($this->builtin_key, self::builtinDefinitions());
    }

    public function isCustomized(): bool
    {
        if (! $this->isBuiltIn()) {
            return false;
        }

        $defaults = self::builtinDefinitions()[$this->builtin_key];

        return $this->name !== $defaults['name']
            || self::normalizeTags($this->arr_tags) !== []
            || $this->rules_hash !== self::computeRulesHash([
                'max_long_side' => $defaults['max_long_side'],
                'max_short_side' => $defaults['max_short_side'],
                'max_frame_rate' => $defaults['max_frame_rate'],
                'video_preset' => $defaults['video_preset'],
                'video_crf' => $defaults['video_crf'],
                'limit_max_bitrate' => $defaults['limit_max_bitrate'],
                'bitrate_ladder' => $defaults['bitrate_ladder'],
                'stereo_bitrate' => $defaults['stereo_bitrate'],
                'surround_bitrate' => $defaults['surround_bitrate'],
            ]);
    }

    public function resetToDefaults(): bool
    {
        if (! $this->isBuiltIn()) {
            return false;
        }

        $defaults = self::builtinDefinitions()[$this->builtin_key];

        $this->update([
            'name' => self::availableBuiltInName($defaults['name'], $this->id),
            'max_long_side' => $defaults['max_long_side'],
            'max_short_side' => $defaults['max_short_side'],
            'max_frame_rate' => $defaults['max_frame_rate'],
            'video_preset' => $defaults['video_preset'],
            'video_crf' => $defaults['video_crf'],
            'limit_max_bitrate' => $defaults['limit_max_bitrate'],
            'bitrate_ladder' => $defaults['bitrate_ladder'],
            'stereo_bitrate' => $defaults['stereo_bitrate'],
            'surround_bitrate' => $defaults['surround_bitrate'],
            'arr_tags' => [],
        ]);

        return true;
    }

    public function maxLevel(): int
    {
        return PlaybackProfile::recommendedMaxLevel(
            $this->max_long_side,
            $this->max_short_side,
            $this->max_frame_rate,
        );
    }

    /**
     * @return array{uhd: int, fhd: int, hd: int, sd: int}
     */
    public function bitrateLimits(): array
    {
        $defaults = PlaybackProfile::defaultBitrateLadder();
        $ladder = $this->bitrate_ladder;

        return [
            'uhd' => (int) ($ladder[0]['maxBitrate'] ?? $defaults[0]['maxBitrate']),
            'fhd' => (int) ($ladder[1]['maxBitrate'] ?? $defaults[1]['maxBitrate']),
            'hd' => (int) ($ladder[2]['maxBitrate'] ?? $defaults[2]['maxBitrate']),
            'sd' => (int) ($ladder[3]['maxBitrate'] ?? $defaults[3]['maxBitrate']),
        ];
    }

    public function toPlaybackProfile(): PlaybackProfile
    {
        return new PlaybackProfile(
            name: $this->name,
            maxLongSide: $this->max_long_side,
            maxShortSide: $this->max_short_side,
            maxFrameRate: $this->max_frame_rate,
            maxLevel: $this->maxLevel(),
            videoProfiles: ['High', 'Main', 'Baseline', 'Constrained Baseline'],
            keptAudioCodecs: ['aac', 'ac3', 'eac3'],
            videoPreset: $this->video_preset,
            videoCrf: $this->video_crf,
            bitrateLadder: $this->bitrate_ladder,
            stereoBitrate: $this->stereo_bitrate,
            surroundBitrate: $this->surround_bitrate,
            limitMaxBitrate: $this->limit_max_bitrate,
        );
    }

    /**
     * @return array{
     *     max_long_side: int|null,
     *     max_short_side: int|null,
     *     max_frame_rate: float|null,
     *     video_preset: string,
     *     video_crf: int,
     *     limit_max_bitrate: bool,
     *     bitrate_ladder: array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>,
     *     stereo_bitrate: int,
     *     surround_bitrate: int
     * }
     */
    private function rulesPayload(): array
    {
        return [
            'max_long_side' => $this->max_long_side,
            'max_short_side' => $this->max_short_side,
            'max_frame_rate' => $this->max_frame_rate,
            'video_preset' => $this->video_preset,
            'video_crf' => $this->video_crf,
            'limit_max_bitrate' => $this->limit_max_bitrate,
            'bitrate_ladder' => $this->bitrate_ladder,
            'stereo_bitrate' => $this->stereo_bitrate,
            'surround_bitrate' => $this->surround_bitrate,
        ];
    }

    private static function availableBuiltInName(string $baseName, ?int $ignoreId = null): string
    {
        $candidate = $baseName;
        $suffix = 2;

        while (self::query()
            ->where('name', $candidate)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $candidate = "{$baseName} (Default".($suffix > 2 ? " {$suffix}" : '').')';
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'max_long_side' => 'integer',
            'max_short_side' => 'integer',
            'max_frame_rate' => 'float',
            'video_crf' => 'integer',
            'limit_max_bitrate' => 'boolean',
            'bitrate_ladder' => 'array',
            'stereo_bitrate' => 'integer',
            'surround_bitrate' => 'integer',
            'arr_tags' => 'array',
        ];
    }
}

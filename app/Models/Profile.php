<?php

namespace App\Models;

use App\Data\PlaybackProfile;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use App\Enums\HdrMode;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;
use App\Support\LanguageCode;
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
 * @property ContainerFormat $container
 * @property VideoCodec $video_codec
 * @property bool $ten_bit
 * @property string|null $hardware_encoder
 * @property HdrMode $hdr_mode
 * @property bool $convert_dv_profile_5
 * @property int|null $max_long_side
 * @property int|null $max_short_side
 * @property float|null $max_frame_rate
 * @property string $video_preset
 * @property int $video_crf
 * @property bool $smart_quality
 * @property int $smart_quality_target
 * @property int|null $smart_quality_min_crf
 * @property int|null $smart_quality_max_crf
 * @property bool $per_scene_quality
 * @property bool $cloud_encoding
 * @property bool $target_bitrate
 * @property bool $limit_max_bitrate
 * @property bool $enforce_max_bitrate
 * @property array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}> $bitrate_ladder
 * @property int $stereo_bitrate
 * @property int $surround_bitrate
 * @property AudioMode $audio_mode
 * @property bool $keep_main_audio_only
 * @property bool $drop_commentary
 * @property bool $drop_accessibility
 * @property AudioLanguageMode $audio_language_mode
 * @property array<int, string>|null $audio_languages
 * @property SubtitleMode $subtitle_mode
 * @property bool $keep_main_subtitle_only
 * @property SubtitleLanguageMode $subtitle_language_mode
 * @property array<int, string>|null $subtitle_languages
 * @property bool $burn_forced_image_subtitles
 * @property bool $drop_ass_subtitles
 * @property bool $fix_language_tags
 * @property array<int, string>|null $arr_tags
 * @property string $rules_hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'builtin_key',
    'is_default',
    'container',
    'video_codec',
    'ten_bit',
    'hardware_encoder',
    'hdr_mode',
    'convert_dv_profile_5',
    'max_long_side',
    'max_short_side',
    'max_frame_rate',
    'video_preset',
    'video_crf',
    'smart_quality',
    'smart_quality_target',
    'smart_quality_min_crf',
    'smart_quality_max_crf',
    'per_scene_quality',
    'cloud_encoding',
    'target_bitrate',
    'limit_max_bitrate',
    'enforce_max_bitrate',
    'bitrate_ladder',
    'stereo_bitrate',
    'surround_bitrate',
    'audio_mode',
    'keep_main_audio_only',
    'drop_commentary',
    'drop_accessibility',
    'audio_language_mode',
    'audio_languages',
    'subtitle_mode',
    'keep_main_subtitle_only',
    'subtitle_language_mode',
    'subtitle_languages',
    'burn_forced_image_subtitles',
    'drop_ass_subtitles',
    'fix_language_tags',
    'arr_tags',
    'rules_hash',
])]
class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory;

    public const string BUILTIN_UNIVERSAL = 'universal';

    public const string BUILTIN_MODERN_TV = 'modern_tv';

    public const string BUILTIN_SPACE_SAVER = 'space_saver';

    public const string BUILTIN_YIFY = 'yify';

    protected static function booted(): void
    {
        static::saving(function (self $profile): void {
            $profile->arr_tags = self::normalizeTags($profile->arr_tags);
            $profile->audio_languages = LanguageCode::normalizeList($profile->audio_languages);
            $profile->subtitle_languages = LanguageCode::normalizeList($profile->subtitle_languages);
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
     *     container: ContainerFormat,
     *     video_codec: VideoCodec,
     *     ten_bit: bool,
     *     hdr_mode: HdrMode,
     *     convert_dv_profile_5: bool,
     *     max_long_side: int|null,
     *     max_short_side: int|null,
     *     max_frame_rate: float|null,
     *     video_preset: string,
     *     video_crf: int,
     *     smart_quality: bool,
     *     smart_quality_target: int,
     *     smart_quality_min_crf: int|null,
     *     smart_quality_max_crf: int|null,
     *     per_scene_quality: bool,
     *     target_bitrate: bool,
     *     limit_max_bitrate: bool,
     *     enforce_max_bitrate: bool,
     *     bitrate_ladder: array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>,
     *     stereo_bitrate: int,
     *     surround_bitrate: int,
     *     audio_mode: AudioMode,
     *     keep_main_audio_only: bool,
     *     drop_commentary: bool,
     *     drop_accessibility: bool,
     *     audio_language_mode: AudioLanguageMode,
     *     audio_languages: array<int, string>,
     *     subtitle_mode: SubtitleMode,
     *     keep_main_subtitle_only: bool,
     *     subtitle_language_mode: SubtitleLanguageMode,
     *     subtitle_languages: array<int, string>,
     *     burn_forced_image_subtitles: bool,
     *     drop_ass_subtitles: bool,
     *     fix_language_tags: bool
     * }>
     */
    public static function builtinDefinitions(): array
    {
        return [
            self::BUILTIN_UNIVERSAL => self::definitionFromPlaybackProfile(self::BUILTIN_UNIVERSAL, PlaybackProfile::universal()),
            self::BUILTIN_MODERN_TV => self::definitionFromPlaybackProfile(self::BUILTIN_MODERN_TV, PlaybackProfile::modernTv()),
            self::BUILTIN_SPACE_SAVER => self::definitionFromPlaybackProfile(self::BUILTIN_SPACE_SAVER, PlaybackProfile::spaceSaver()),
            self::BUILTIN_YIFY => self::definitionFromPlaybackProfile(self::BUILTIN_YIFY, PlaybackProfile::yify()),
        ];
    }

    /**
     * @return array{
     *     name: string,
     *     builtin_key: string,
     *     container: ContainerFormat,
     *     video_codec: VideoCodec,
     *     ten_bit: bool,
     *     hdr_mode: HdrMode,
     *     convert_dv_profile_5: bool,
     *     max_long_side: int|null,
     *     max_short_side: int|null,
     *     max_frame_rate: float|null,
     *     video_preset: string,
     *     video_crf: int,
     *     smart_quality: bool,
     *     smart_quality_target: int,
     *     smart_quality_min_crf: int|null,
     *     smart_quality_max_crf: int|null,
     *     per_scene_quality: bool,
     *     target_bitrate: bool,
     *     limit_max_bitrate: bool,
     *     enforce_max_bitrate: bool,
     *     bitrate_ladder: array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>,
     *     stereo_bitrate: int,
     *     surround_bitrate: int,
     *     audio_mode: AudioMode,
     *     keep_main_audio_only: bool,
     *     drop_commentary: bool,
     *     drop_accessibility: bool,
     *     audio_language_mode: AudioLanguageMode,
     *     audio_languages: array<int, string>,
     *     subtitle_mode: SubtitleMode,
     *     keep_main_subtitle_only: bool,
     *     subtitle_language_mode: SubtitleLanguageMode,
     *     subtitle_languages: array<int, string>,
     *     burn_forced_image_subtitles: bool,
     *     drop_ass_subtitles: bool,
     *     fix_language_tags: bool
     * }
     */
    private static function definitionFromPlaybackProfile(string $key, PlaybackProfile $profile): array
    {
        return [
            'name' => $profile->name,
            'builtin_key' => $key,
            'container' => $profile->container,
            'video_codec' => $profile->videoCodec,
            'ten_bit' => $profile->tenBit,
            'hdr_mode' => $profile->hdrMode,
            'convert_dv_profile_5' => $profile->convertDvProfile5,
            'max_long_side' => $profile->maxLongSide,
            'max_short_side' => $profile->maxShortSide,
            'max_frame_rate' => $profile->maxFrameRate,
            'video_preset' => $profile->videoPreset,
            'video_crf' => $profile->videoCrf,
            'smart_quality' => $profile->smartQuality,
            'smart_quality_target' => $profile->smartQualityTarget,
            'smart_quality_min_crf' => $profile->smartQualityMinCrf,
            'smart_quality_max_crf' => $profile->smartQualityMaxCrf,
            'per_scene_quality' => $profile->perSceneQuality,
            'target_bitrate' => $profile->targetBitrate,
            'limit_max_bitrate' => $profile->limitMaxBitrate,
            'enforce_max_bitrate' => $profile->enforceMaxBitrate,
            'bitrate_ladder' => $profile->bitrateLadder,
            'stereo_bitrate' => $profile->stereoBitrate,
            'surround_bitrate' => $profile->surroundBitrate,
            'audio_mode' => $profile->audioMode,
            'keep_main_audio_only' => $profile->keepMainAudioOnly,
            'drop_commentary' => $profile->dropCommentary,
            'drop_accessibility' => $profile->dropAccessibility,
            'audio_language_mode' => $profile->audioLanguageMode,
            'audio_languages' => $profile->audioLanguages,
            'subtitle_mode' => $profile->subtitleMode,
            'keep_main_subtitle_only' => $profile->keepMainSubtitleOnly,
            'subtitle_language_mode' => $profile->subtitleLanguageMode,
            'subtitle_languages' => $profile->subtitleLanguages,
            'burn_forced_image_subtitles' => $profile->burnForcedImageSubtitles,
            'drop_ass_subtitles' => $profile->dropAssSubtitles,
            'fix_language_tags' => $profile->fixLanguageTags,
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
     *     container?: ContainerFormat|string|null,
     *     video_codec?: VideoCodec|string|null,
     *     ten_bit?: bool,
     *     hdr_mode?: HdrMode|string|null,
     *     convert_dv_profile_5?: bool,
     *     max_long_side: int|null,
     *     max_short_side: int|null,
     *     max_frame_rate: float|null,
     *     video_preset: string,
     *     video_crf: int,
     *     smart_quality?: bool,
     *     smart_quality_target?: int,
     *     smart_quality_min_crf?: int|null,
     *     smart_quality_max_crf?: int|null,
     *     per_scene_quality?: bool,
     *     target_bitrate?: bool,
     *     limit_max_bitrate: bool,
     *     enforce_max_bitrate?: bool,
     *     bitrate_ladder: array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>,
     *     stereo_bitrate: int,
     *     surround_bitrate: int,
     *     audio_mode?: AudioMode|string|null,
     *     keep_main_audio_only?: bool,
     *     drop_commentary?: bool,
     *     drop_accessibility?: bool,
     *     audio_language_mode?: AudioLanguageMode|string|null,
     *     audio_languages?: array<int, string>|null,
     *     subtitle_mode?: SubtitleMode|string|null,
     *     keep_main_subtitle_only?: bool,
     *     subtitle_language_mode?: SubtitleLanguageMode|string|null,
     *     subtitle_languages?: array<int, string>|null,
     *     burn_forced_image_subtitles?: bool,
     *     drop_ass_subtitles?: bool,
     *     fix_language_tags?: bool
     * }  $rules
     */
    public static function computeRulesHash(array $rules): string
    {
        $maxLevel = PlaybackProfile::recommendedMaxLevel(
            $rules['max_long_side'],
            $rules['max_short_side'],
            $rules['max_frame_rate'],
        );

        $container = $rules['container'] ?? ContainerFormat::Mp4;
        $containerValue = $container instanceof ContainerFormat ? $container->value : (string) $container;

        $videoCodec = $rules['video_codec'] ?? VideoCodec::H264;
        $videoCodecValue = $videoCodec instanceof VideoCodec ? $videoCodec->value : (string) $videoCodec;

        $hdrMode = $rules['hdr_mode'] ?? HdrMode::Tonemap;
        $hdrModeValue = $videoCodecValue === VideoCodec::H264->value
            ? HdrMode::Tonemap->value
            : ($hdrMode instanceof HdrMode ? $hdrMode->value : (string) $hdrMode);

        $audioMode = $rules['audio_mode'] ?? AudioMode::Universal;
        $audioModeValue = $audioMode instanceof AudioMode ? $audioMode->value : (string) $audioMode;

        $languageMode = $rules['audio_language_mode'] ?? AudioLanguageMode::All;
        $languageModeValue = $languageMode instanceof AudioLanguageMode ? $languageMode->value : (string) $languageMode;

        $languages = $languageModeValue === AudioLanguageMode::All->value
            ? []
            : LanguageCode::normalizeList($rules['audio_languages'] ?? []);

        $subtitleMode = $rules['subtitle_mode'] ?? SubtitleMode::Embedded;
        $subtitleModeValue = $subtitleMode instanceof SubtitleMode ? $subtitleMode->value : (string) $subtitleMode;

        $subtitleLanguageMode = $rules['subtitle_language_mode'] ?? SubtitleLanguageMode::All;
        $subtitleLanguageModeValue = $subtitleLanguageMode instanceof SubtitleLanguageMode ? $subtitleLanguageMode->value : (string) $subtitleLanguageMode;

        $subtitleLanguages = $subtitleModeValue === SubtitleMode::Remove->value || $subtitleLanguageModeValue === SubtitleLanguageMode::All->value
            ? []
            : LanguageCode::normalizeList($rules['subtitle_languages'] ?? []);

        $targetBitrate = $videoCodecValue === VideoCodec::H264->value && (bool) ($rules['target_bitrate'] ?? false);
        $usesBitrateLimits = $rules['limit_max_bitrate'] || $targetBitrate;

        $payload = [
            'max_long_side' => $rules['max_long_side'],
            'max_short_side' => $rules['max_short_side'],
            'max_frame_rate' => $rules['max_frame_rate'] !== null ? round((float) $rules['max_frame_rate'], 3) : null,
            'max_level' => $maxLevel,
            'video_preset' => $rules['video_preset'],
            'video_crf' => (int) $rules['video_crf'],
            'limit_max_bitrate' => (bool) $rules['limit_max_bitrate'],
            'enforce_max_bitrate' => $usesBitrateLimits && (bool) ($rules['enforce_max_bitrate'] ?? false),
            'bitrate_ladder' => $usesBitrateLimits ? $rules['bitrate_ladder'] : null,
            'stereo_bitrate' => (int) $rules['stereo_bitrate'],
            'surround_bitrate' => (int) $rules['surround_bitrate'],
            'container' => $containerValue,
            'video_codec' => $videoCodecValue,
            'hdr_mode' => $hdrModeValue,
            'convert_dv_profile_5' => $hdrModeValue === HdrMode::Keep->value && (bool) ($rules['convert_dv_profile_5'] ?? false),
            'audio_mode' => $audioModeValue,
            'keep_main_audio_only' => (bool) ($rules['keep_main_audio_only'] ?? false),
            'drop_commentary' => (bool) ($rules['drop_commentary'] ?? false),
            'drop_accessibility' => (bool) ($rules['drop_accessibility'] ?? false),
            'audio_language_mode' => $languageModeValue,
            'audio_languages' => $languages,
            'subtitle_mode' => $subtitleModeValue,
            'subtitle_language_mode' => $subtitleModeValue === SubtitleMode::Remove->value ? SubtitleLanguageMode::All->value : $subtitleLanguageModeValue,
            'subtitle_languages' => $subtitleLanguages,
            'burn_forced_image_subtitles' => (bool) ($rules['burn_forced_image_subtitles'] ?? false),
            'drop_ass_subtitles' => $containerValue === ContainerFormat::Mp4->value
                && $subtitleModeValue === SubtitleMode::Embedded->value
                && (bool) ($rules['drop_ass_subtitles'] ?? true),
            'fix_language_tags' => (bool) ($rules['fix_language_tags'] ?? false),
        ];

        if ((bool) ($rules['smart_quality'] ?? false)) {
            $payload['smart_quality'] = true;
            $payload['smart_quality_target'] = (int) ($rules['smart_quality_target'] ?? 95);

            if ((bool) ($rules['per_scene_quality'] ?? false)) {
                $payload['per_scene_quality'] = true;
            } else {
                $payload = [
                    ...$payload,
                    ...collect($rules)->only(['smart_quality_min_crf', 'smart_quality_max_crf'])->whereNotNull(),
                ];
            }
        }

        if ($targetBitrate) {
            $payload['target_bitrate'] = true;
        }

        if (VideoCodec::from($videoCodecValue)->targetCodec() === 'hevc' && (bool) ($rules['ten_bit'] ?? false)) {
            $payload['ten_bit'] = true;
        }

        if ($subtitleModeValue !== SubtitleMode::Remove->value && (bool) ($rules['keep_main_subtitle_only'] ?? false)) {
            $payload['keep_main_subtitle_only'] = true;
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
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
            || $this->hardware_encoder !== null
            || $this->cloud_encoding
            || $this->rules_hash !== self::computeRulesHash([
                'container' => $defaults['container'],
                'video_codec' => $defaults['video_codec'],
                'ten_bit' => $defaults['ten_bit'],
                'hdr_mode' => $defaults['hdr_mode'],
                'convert_dv_profile_5' => $defaults['convert_dv_profile_5'],
                'max_long_side' => $defaults['max_long_side'],
                'max_short_side' => $defaults['max_short_side'],
                'max_frame_rate' => $defaults['max_frame_rate'],
                'video_preset' => $defaults['video_preset'],
                'video_crf' => $defaults['video_crf'],
                'smart_quality' => $defaults['smart_quality'],
                'smart_quality_target' => $defaults['smart_quality_target'],
                'smart_quality_min_crf' => $defaults['smart_quality_min_crf'],
                'smart_quality_max_crf' => $defaults['smart_quality_max_crf'],
                'per_scene_quality' => $defaults['per_scene_quality'],
                'target_bitrate' => $defaults['target_bitrate'],
                'limit_max_bitrate' => $defaults['limit_max_bitrate'],
                'enforce_max_bitrate' => $defaults['enforce_max_bitrate'],
                'bitrate_ladder' => $defaults['bitrate_ladder'],
                'stereo_bitrate' => $defaults['stereo_bitrate'],
                'surround_bitrate' => $defaults['surround_bitrate'],
                'audio_mode' => $defaults['audio_mode'],
                'keep_main_audio_only' => $defaults['keep_main_audio_only'],
                'drop_commentary' => $defaults['drop_commentary'],
                'drop_accessibility' => $defaults['drop_accessibility'],
                'audio_language_mode' => $defaults['audio_language_mode'],
                'audio_languages' => $defaults['audio_languages'],
                'subtitle_mode' => $defaults['subtitle_mode'],
                'keep_main_subtitle_only' => $defaults['keep_main_subtitle_only'],
                'subtitle_language_mode' => $defaults['subtitle_language_mode'],
                'subtitle_languages' => $defaults['subtitle_languages'],
                'burn_forced_image_subtitles' => $defaults['burn_forced_image_subtitles'],
                'drop_ass_subtitles' => $defaults['drop_ass_subtitles'],
                'fix_language_tags' => $defaults['fix_language_tags'],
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
            'container' => $defaults['container'],
            'video_codec' => $defaults['video_codec'],
            'ten_bit' => $defaults['ten_bit'],
            'hdr_mode' => $defaults['hdr_mode'],
            'convert_dv_profile_5' => $defaults['convert_dv_profile_5'],
            'max_long_side' => $defaults['max_long_side'],
            'max_short_side' => $defaults['max_short_side'],
            'max_frame_rate' => $defaults['max_frame_rate'],
            'video_preset' => $defaults['video_preset'],
            'video_crf' => $defaults['video_crf'],
            'smart_quality' => $defaults['smart_quality'],
            'smart_quality_target' => $defaults['smart_quality_target'],
            'smart_quality_min_crf' => $defaults['smart_quality_min_crf'],
            'smart_quality_max_crf' => $defaults['smart_quality_max_crf'],
            'per_scene_quality' => $defaults['per_scene_quality'],
            'target_bitrate' => $defaults['target_bitrate'],
            'limit_max_bitrate' => $defaults['limit_max_bitrate'],
            'enforce_max_bitrate' => $defaults['enforce_max_bitrate'],
            'bitrate_ladder' => $defaults['bitrate_ladder'],
            'stereo_bitrate' => $defaults['stereo_bitrate'],
            'surround_bitrate' => $defaults['surround_bitrate'],
            'audio_mode' => $defaults['audio_mode'],
            'keep_main_audio_only' => $defaults['keep_main_audio_only'],
            'drop_commentary' => $defaults['drop_commentary'],
            'drop_accessibility' => $defaults['drop_accessibility'],
            'audio_language_mode' => $defaults['audio_language_mode'],
            'audio_languages' => $defaults['audio_languages'],
            'subtitle_mode' => $defaults['subtitle_mode'],
            'keep_main_subtitle_only' => $defaults['keep_main_subtitle_only'],
            'subtitle_language_mode' => $defaults['subtitle_language_mode'],
            'subtitle_languages' => $defaults['subtitle_languages'],
            'burn_forced_image_subtitles' => $defaults['burn_forced_image_subtitles'],
            'drop_ass_subtitles' => $defaults['drop_ass_subtitles'],
            'fix_language_tags' => $defaults['fix_language_tags'],
            'hardware_encoder' => null,
            'cloud_encoding' => false,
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
        $container = $this->container ?? ContainerFormat::Mp4;
        $videoCodec = $this->video_codec ?? VideoCodec::H264;
        $hdrMode = $videoCodec->allowsHdr() ? ($this->hdr_mode ?? HdrMode::Tonemap) : HdrMode::Tonemap;
        $audioMode = $this->audio_mode ?? AudioMode::Universal;
        $audioLanguageMode = $this->audio_language_mode ?? AudioLanguageMode::All;
        $subtitleMode = $this->subtitle_mode ?? SubtitleMode::Embedded;
        $subtitleLanguageMode = $this->subtitle_language_mode ?? SubtitleLanguageMode::All;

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
            container: $container,
            audioMode: $audioMode,
            keepMainAudioOnly: (bool) $this->keep_main_audio_only,
            dropCommentary: (bool) $this->drop_commentary,
            dropAccessibility: (bool) $this->drop_accessibility,
            audioLanguageMode: $audioLanguageMode,
            audioLanguages: LanguageCode::normalizeList($this->audio_languages),
            subtitleMode: $subtitleMode,
            keepMainSubtitleOnly: (bool) $this->keep_main_subtitle_only,
            subtitleLanguageMode: $subtitleLanguageMode,
            subtitleLanguages: LanguageCode::normalizeList($this->subtitle_languages),
            burnForcedImageSubtitles: (bool) $this->burn_forced_image_subtitles,
            dropAssSubtitles: (bool) $this->drop_ass_subtitles,
            fixLanguageTags: (bool) $this->fix_language_tags,
            videoCodec: $videoCodec,
            tenBit: (bool) $this->ten_bit,
            hdrMode: $hdrMode,
            convertDvProfile5: $hdrMode === HdrMode::Keep && (bool) $this->convert_dv_profile_5,
            enforceMaxBitrate: ($this->limit_max_bitrate || $this->aimsForTargetBitrate()) && (bool) $this->enforce_max_bitrate,
            smartQuality: $hdrMode !== HdrMode::Keep && (bool) $this->smart_quality,
            smartQualityTarget: (int) ($this->smart_quality_target ?: 95),
            smartQualityMinCrf: $this->per_scene_quality ? null : $this->smart_quality_min_crf,
            smartQualityMaxCrf: $this->per_scene_quality ? null : $this->smart_quality_max_crf,
            perSceneQuality: $hdrMode !== HdrMode::Keep && (bool) $this->smart_quality && (bool) $this->per_scene_quality,
            targetBitrate: $this->aimsForTargetBitrate(),
            hardwareEncoder: $this->hardware_encoder,
            cloudEncoding: (bool) $this->cloud_encoding,
        );
    }

    private function aimsForTargetBitrate(): bool
    {
        return $this->target_bitrate && ($this->video_codec ?? VideoCodec::H264) === VideoCodec::H264;
    }

    /**
     * @return array{
     *     container: ContainerFormat,
     *     video_codec: VideoCodec,
     *     ten_bit: bool,
     *     hdr_mode: HdrMode,
     *     convert_dv_profile_5: bool,
     *     max_long_side: int|null,
     *     max_short_side: int|null,
     *     max_frame_rate: float|null,
     *     video_preset: string,
     *     video_crf: int,
     *     smart_quality: bool,
     *     smart_quality_target: int,
     *     smart_quality_min_crf: int|null,
     *     smart_quality_max_crf: int|null,
     *     per_scene_quality: bool,
     *     target_bitrate: bool,
     *     limit_max_bitrate: bool,
     *     enforce_max_bitrate: bool,
     *     bitrate_ladder: array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>,
     *     stereo_bitrate: int,
     *     surround_bitrate: int,
     *     audio_mode: AudioMode,
     *     keep_main_audio_only: bool,
     *     drop_commentary: bool,
     *     drop_accessibility: bool,
     *     audio_language_mode: AudioLanguageMode,
     *     audio_languages: array<int, string>,
     *     subtitle_mode: SubtitleMode,
     *     keep_main_subtitle_only: bool,
     *     subtitle_language_mode: SubtitleLanguageMode,
     *     subtitle_languages: array<int, string>,
     *     burn_forced_image_subtitles: bool,
     *     drop_ass_subtitles: bool,
     *     fix_language_tags: bool
     * }
     */
    private function rulesPayload(): array
    {
        return [
            'container' => $this->container ?? ContainerFormat::Mp4,
            'video_codec' => $this->video_codec ?? VideoCodec::H264,
            'ten_bit' => (bool) $this->ten_bit,
            'hdr_mode' => $this->hdr_mode ?? HdrMode::Tonemap,
            'convert_dv_profile_5' => (bool) $this->convert_dv_profile_5,
            'max_long_side' => $this->max_long_side,
            'max_short_side' => $this->max_short_side,
            'max_frame_rate' => $this->max_frame_rate,
            'video_preset' => $this->video_preset,
            'video_crf' => $this->video_crf,
            'smart_quality' => (bool) $this->smart_quality,
            'smart_quality_target' => (int) ($this->smart_quality_target ?: 95),
            'smart_quality_min_crf' => $this->smart_quality_min_crf,
            'smart_quality_max_crf' => $this->smart_quality_max_crf,
            'per_scene_quality' => (bool) $this->smart_quality && (bool) $this->per_scene_quality,
            'target_bitrate' => $this->aimsForTargetBitrate(),
            'limit_max_bitrate' => $this->limit_max_bitrate,
            'enforce_max_bitrate' => ($this->limit_max_bitrate || $this->aimsForTargetBitrate()) && (bool) $this->enforce_max_bitrate,
            'bitrate_ladder' => $this->bitrate_ladder,
            'stereo_bitrate' => $this->stereo_bitrate,
            'surround_bitrate' => $this->surround_bitrate,
            'audio_mode' => $this->audio_mode ?? AudioMode::Universal,
            'keep_main_audio_only' => (bool) $this->keep_main_audio_only,
            'drop_commentary' => (bool) $this->drop_commentary,
            'drop_accessibility' => (bool) $this->drop_accessibility,
            'audio_language_mode' => $this->audio_language_mode ?? AudioLanguageMode::All,
            'audio_languages' => LanguageCode::normalizeList($this->audio_languages),
            'subtitle_mode' => $this->subtitle_mode ?? SubtitleMode::Embedded,
            'keep_main_subtitle_only' => (bool) $this->keep_main_subtitle_only,
            'subtitle_language_mode' => $this->subtitle_language_mode ?? SubtitleLanguageMode::All,
            'subtitle_languages' => LanguageCode::normalizeList($this->subtitle_languages),
            'burn_forced_image_subtitles' => (bool) $this->burn_forced_image_subtitles,
            'drop_ass_subtitles' => (bool) $this->drop_ass_subtitles,
            'fix_language_tags' => (bool) $this->fix_language_tags,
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
            'container' => ContainerFormat::class,
            'video_codec' => VideoCodec::class,
            'ten_bit' => 'boolean',
            'hdr_mode' => HdrMode::class,
            'convert_dv_profile_5' => 'boolean',
            'max_long_side' => 'integer',
            'max_short_side' => 'integer',
            'max_frame_rate' => 'float',
            'video_crf' => 'integer',
            'smart_quality' => 'boolean',
            'smart_quality_target' => 'integer',
            'smart_quality_min_crf' => 'integer',
            'smart_quality_max_crf' => 'integer',
            'per_scene_quality' => 'boolean',
            'cloud_encoding' => 'boolean',
            'target_bitrate' => 'boolean',
            'limit_max_bitrate' => 'boolean',
            'enforce_max_bitrate' => 'boolean',
            'bitrate_ladder' => 'array',
            'stereo_bitrate' => 'integer',
            'surround_bitrate' => 'integer',
            'audio_mode' => AudioMode::class,
            'keep_main_audio_only' => 'boolean',
            'drop_commentary' => 'boolean',
            'drop_accessibility' => 'boolean',
            'audio_language_mode' => AudioLanguageMode::class,
            'audio_languages' => 'array',
            'subtitle_mode' => SubtitleMode::class,
            'keep_main_subtitle_only' => 'boolean',
            'subtitle_language_mode' => SubtitleLanguageMode::class,
            'subtitle_languages' => 'array',
            'burn_forced_image_subtitles' => 'boolean',
            'drop_ass_subtitles' => 'boolean',
            'fix_language_tags' => 'boolean',
            'arr_tags' => 'array',
        ];
    }
}

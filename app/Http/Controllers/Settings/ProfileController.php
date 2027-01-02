<?php

namespace App\Http\Controllers\Settings;

use App\Actions\FindOptimalCrf;
use App\Actions\ListHardwareEncoders;
use App\Actions\QueueProfileReanalysis;
use App\Data\EncodingSettings;
use App\Data\PlaybackProfile;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use App\Enums\HdrMode;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileRequest;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use App\Support\LanguageCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function index(ListHardwareEncoders $listHardwareEncoders): Response
    {
        $profiles = Profile::query()
            ->withCount(['movies', 'series'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return Inertia::render('settings/Profiles', [
            'profiles' => $profiles->map(fn (Profile $profile): array => [
                'id' => $profile->id,
                'name' => $profile->name,
                'builtinKey' => $profile->builtin_key,
                'isDefault' => $profile->is_default,
                'isBuiltIn' => $profile->isBuiltIn(),
                'isCustomized' => $profile->isCustomized(),
                'container' => $profile->container->value,
                'videoCodec' => $profile->video_codec->value,
                'tenBit' => $profile->ten_bit,
                'hdrMode' => $profile->hdr_mode->value,
                'convertDvProfile5' => $profile->convert_dv_profile_5,
                'maxLongSide' => $profile->max_long_side,
                'maxShortSide' => $profile->max_short_side,
                'maxFrameRate' => $profile->max_frame_rate,
                'maxLevel' => $profile->maxLevel(),
                'videoPreset' => $profile->video_preset,
                'videoCrf' => $profile->video_crf,
                'smartQuality' => $profile->smart_quality,
                'smartQualityTarget' => $profile->smart_quality_target,
                'smartQualityMinCrf' => $profile->smart_quality_min_crf,
                'smartQualityMaxCrf' => $profile->smart_quality_max_crf,
                'perSceneQuality' => $profile->per_scene_quality,
                'cloudEncoding' => $profile->cloud_encoding,
                'targetBitrate' => $profile->target_bitrate,
                'limitMaxBitrate' => $profile->limit_max_bitrate,
                'enforceMaxBitrate' => $profile->enforce_max_bitrate,
                'bitrateLimits' => $profile->bitrateLimits(),
                'hardwareEncoder' => $profile->hardware_encoder,
                'stereoBitrate' => $profile->stereo_bitrate,
                'audioMode' => $profile->audio_mode->value,
                'keepMainAudioOnly' => $profile->keep_main_audio_only,
                'dropCommentary' => $profile->drop_commentary,
                'dropAccessibility' => $profile->drop_accessibility,
                'audioLanguageMode' => $profile->audio_language_mode->value,
                'audioLanguages' => LanguageCode::normalizeList($profile->audio_languages),
                'subtitleMode' => $profile->subtitle_mode->value,
                'keepMainSubtitleOnly' => $profile->keep_main_subtitle_only,
                'subtitleLanguageMode' => $profile->subtitle_language_mode->value,
                'subtitleLanguages' => LanguageCode::normalizeList($profile->subtitle_languages),
                'burnForcedImageSubtitles' => $profile->burn_forced_image_subtitles,
                'dropAssSubtitles' => $profile->drop_ass_subtitles,
                'fixLanguageTags' => $profile->fix_language_tags,
                'arrTags' => Profile::normalizeTags($profile->arr_tags),
                'moviesCount' => (int) ($profile->getAttribute('movies_count') ?? 0),
                'seriesCount' => (int) ($profile->getAttribute('series_count') ?? 0),
            ])->values()->all(),
            'presets' => PlaybackProfile::VIDEO_PRESETS,
            'svtAv1Presets' => PlaybackProfile::SVT_AV1_PRESETS,
            'smartQualityTargets' => PlaybackProfile::SMART_QUALITY_TARGETS,
            'smartQualityCrfLimits' => [
                'processorMinimum' => FindOptimalCrf::MIN_CRF,
                'hardwareMinimum' => FindOptimalCrf::MIN_HARDWARE_CRF,
                'maximum' => FindOptimalCrf::MAX_CRF,
                'av1Maximum' => FindOptimalCrf::MAX_AV1_CRF,
            ],
            'stereoBitrateOptions' => PlaybackProfile::STEREO_BITRATE_OPTIONS,
            'availableTags' => $this->availableArrTags($profiles),
            'languageOptions' => LanguageCode::options(),
            'defaultBitrateLimits' => [
                'uhd' => 12000,
                'fhd' => 6000,
                'hd' => 3000,
                'sd' => 1500,
            ],
            'hardwareEncoders' => $listHardwareEncoders->handle(),
            'usesCloud' => EncodingSettings::current()->usesCloud(),
            'globalHardwareEncoder' => EncodingSettings::current()->hardwareEncoder,
            'hasBuiltInDrift' => Profile::hasBuiltInDrift(),
        ]);
    }

    public function store(ProfileRequest $request, QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        $attributes = $this->attributesFromRequest($request);

        DB::transaction(function () use ($attributes): void {
            if ($attributes['is_default']) {
                Profile::query()->where('is_default', true)->update(['is_default' => false]);
            }

            Profile::query()->create($attributes);
        });

        $requeued = ($attributes['is_default'] || $attributes['arr_tags'] !== [])
            ? $queueProfileReanalysis->forLibrary()
            : 0;

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $requeued > 0
                ? __('Profile added. Queued :count :files for re-analysis.', ['count' => $requeued, 'files' => Str::plural('file', $requeued)])
                : __('Profile added.'),
        ]);

        return back();
    }

    public function update(ProfileRequest $request, Profile $profile, QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        $previousHash = $profile->rules_hash;
        $previousDefault = $profile->is_default;
        $previousTags = Profile::normalizeTags($profile->arr_tags);
        $attributes = $this->attributesFromRequest($request, $profile);

        DB::transaction(function () use ($profile, $attributes): void {
            if ($attributes['is_default'] && ! $profile->is_default) {
                Profile::query()->where('is_default', true)->update(['is_default' => false]);
            }

            $profile->update($attributes);
        });

        $profile->refresh();
        $rulesChanged = $profile->rules_hash !== $previousHash
            || $profile->is_default !== $previousDefault
            || Profile::normalizeTags($profile->arr_tags) !== $previousTags;

        $requeued = $rulesChanged ? $queueProfileReanalysis->forLibrary() : 0;

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $requeued > 0
                ? __('Profile saved. Queued :count :files for re-analysis.', ['count' => $requeued, 'files' => Str::plural('file', $requeued)])
                : __('Profile saved.'),
        ]);

        return back();
    }

    public function destroy(Profile $profile): RedirectResponse
    {
        if ($profile->is_default) {
            throw ValidationException::withMessages([
                'profile' => "You can't delete the default profile. Set another profile as default first.",
            ]);
        }

        $moviesCount = $profile->movies()->count();
        $seriesCount = $profile->series()->count();

        if ($moviesCount > 0 || $seriesCount > 0) {
            $parts = collect([
                $moviesCount > 0 ? "{$moviesCount} ".Str::plural('movie', $moviesCount) : null,
                $seriesCount > 0 ? "{$seriesCount} series" : null,
            ])->filter()->join(' and ');

            throw ValidationException::withMessages([
                'profile' => "This profile is assigned to {$parts}. Reassign them before deleting it.",
            ]);
        }

        $profile->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile deleted.')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function attributesFromRequest(ProfileRequest $request, ?Profile $existing = null): array
    {
        $defaults = PlaybackProfile::universal();

        $videoCodec = $request->has('video_codec')
            ? VideoCodec::from($request->string('video_codec')->toString())
            : ($existing !== null ? $existing->video_codec : $defaults->videoCodec);

        $targetBitrate = $videoCodec === VideoCodec::H264
            && ($request->has('target_bitrate')
                ? $request->boolean('target_bitrate')
                : ($existing !== null ? $existing->target_bitrate : $defaults->targetBitrate));

        $limitMaxBitrate = ! $targetBitrate && $request->boolean('limit_max_bitrate');

        $bitrateLadder = $limitMaxBitrate || $targetBitrate
            ? Profile::ladderFromLimits(
                uhd: $request->integer('max_bitrate_uhd'),
                fhd: $request->integer('max_bitrate_fhd'),
                hd: $request->integer('max_bitrate_hd'),
                sd: $request->integer('max_bitrate_sd'),
            )
            : ($existing !== null ? $existing->bitrate_ladder : $defaults->bitrateLadder);

        $container = $request->has('container')
            ? ContainerFormat::from($request->string('container')->toString())
            : ($existing !== null ? $existing->container : $defaults->container);

        $hdrMode = $videoCodec->allowsHdr()
            ? ($request->has('hdr_mode')
                ? HdrMode::from($request->string('hdr_mode')->toString())
                : ($existing !== null ? $existing->hdr_mode : $defaults->hdrMode))
            : HdrMode::Tonemap;

        $convertDvProfile5 = $hdrMode === HdrMode::Keep
            && ($request->has('convert_dv_profile_5')
                ? $request->boolean('convert_dv_profile_5')
                : ($existing !== null ? $existing->convert_dv_profile_5 : $defaults->convertDvProfile5));

        $smartQuality = ! $targetBitrate
            && $hdrMode !== HdrMode::Keep
            && ($request->has('smart_quality')
                ? $request->boolean('smart_quality')
                : ($existing !== null ? $existing->smart_quality : $defaults->smartQuality));

        $audioMode = $request->has('audio_mode')
            ? AudioMode::from($request->string('audio_mode')->toString())
            : ($existing !== null ? $existing->audio_mode : $defaults->audioMode);

        $audioLanguageMode = $request->has('audio_language_mode')
            ? AudioLanguageMode::from($request->string('audio_language_mode')->toString())
            : ($existing !== null ? $existing->audio_language_mode : $defaults->audioLanguageMode);

        $audioLanguages = $audioLanguageMode === AudioLanguageMode::All
            ? ($existing !== null ? LanguageCode::normalizeList($existing->audio_languages) : [])
            : LanguageCode::normalizeList($request->input('audio_languages'));

        $subtitleMode = $request->has('subtitle_mode')
            ? SubtitleMode::from($request->string('subtitle_mode')->toString())
            : ($existing !== null ? $existing->subtitle_mode : $defaults->subtitleMode);

        $subtitleLanguageMode = $request->has('subtitle_language_mode')
            ? SubtitleLanguageMode::from($request->string('subtitle_language_mode')->toString())
            : ($existing !== null ? $existing->subtitle_language_mode : $defaults->subtitleLanguageMode);

        $subtitleLanguages = $subtitleMode === SubtitleMode::Remove || $subtitleLanguageMode === SubtitleLanguageMode::All
            ? ($existing !== null ? LanguageCode::normalizeList($existing->subtitle_languages) : [])
            : LanguageCode::normalizeList($request->input('subtitle_languages'));

        return [
            'name' => $request->string('name')->toString(),
            'is_default' => $request->boolean('is_default'),
            'container' => $container,
            'video_codec' => $videoCodec,
            'ten_bit' => $videoCodec->targetCodec() === 'hevc'
                && $request->boolean('ten_bit', $existing?->video_codec->targetCodec() !== 'hevc' || $existing->ten_bit),
            'hdr_mode' => $hdrMode,
            'convert_dv_profile_5' => $convertDvProfile5,
            'max_long_side' => $request->filled('max_long_side') ? $request->integer('max_long_side') : null,
            'max_short_side' => $request->filled('max_short_side') ? $request->integer('max_short_side') : null,
            'max_frame_rate' => $request->filled('max_frame_rate') ? (float) $request->input('max_frame_rate') : null,
            'video_preset' => $request->string('video_preset')->toString(),
            'video_crf' => $request->integer('video_crf'),
            'smart_quality' => $smartQuality,
            'smart_quality_target' => $request->has('smart_quality_target')
                ? $request->integer('smart_quality_target')
                : ($existing !== null ? $existing->smart_quality_target : $defaults->smartQualityTarget),
            'smart_quality_min_crf' => $request->has('smart_quality_min_crf')
                ? ($request->filled('smart_quality_min_crf') ? $request->integer('smart_quality_min_crf') : null)
                : $existing?->smart_quality_min_crf,
            'smart_quality_max_crf' => $request->has('smart_quality_max_crf')
                ? ($request->filled('smart_quality_max_crf') ? $request->integer('smart_quality_max_crf') : null)
                : $existing?->smart_quality_max_crf,
            'per_scene_quality' => $smartQuality
                && ($request->has('per_scene_quality')
                    ? $request->boolean('per_scene_quality')
                    : ($existing !== null ? $existing->per_scene_quality : $defaults->perSceneQuality)),
            'target_bitrate' => $targetBitrate,
            'limit_max_bitrate' => $limitMaxBitrate,
            'enforce_max_bitrate' => ($limitMaxBitrate || $targetBitrate)
                && ($request->has('enforce_max_bitrate')
                    ? $request->boolean('enforce_max_bitrate')
                    : ($existing !== null ? $existing->enforce_max_bitrate : $defaults->enforceMaxBitrate)),
            'bitrate_ladder' => $bitrateLadder,
            'cloud_encoding' => $request->boolean('cloud_encoding', $existing !== null && $existing->cloud_encoding),
            'hardware_encoder' => $request->has('hardware_encoder')
                ? $request->input('hardware_encoder')
                : $existing?->hardware_encoder,
            'stereo_bitrate' => $request->has('stereo_bitrate')
                ? $request->integer('stereo_bitrate')
                : ($existing !== null ? $existing->stereo_bitrate : $defaults->stereoBitrate),
            'surround_bitrate' => $existing !== null ? $existing->surround_bitrate : $defaults->surroundBitrate,
            'audio_mode' => $audioMode,
            'keep_main_audio_only' => $request->has('keep_main_audio_only')
                ? $request->boolean('keep_main_audio_only')
                : ($existing !== null ? $existing->keep_main_audio_only : $defaults->keepMainAudioOnly),
            'drop_commentary' => $request->has('drop_commentary')
                ? $request->boolean('drop_commentary')
                : ($existing !== null ? $existing->drop_commentary : $defaults->dropCommentary),
            'drop_accessibility' => $request->has('drop_accessibility')
                ? $request->boolean('drop_accessibility')
                : ($existing !== null ? $existing->drop_accessibility : $defaults->dropAccessibility),
            'audio_language_mode' => $audioLanguageMode,
            'audio_languages' => $audioLanguages,
            'subtitle_mode' => $subtitleMode,
            'keep_main_subtitle_only' => $request->has('keep_main_subtitle_only')
                ? $request->boolean('keep_main_subtitle_only')
                : ($existing !== null ? $existing->keep_main_subtitle_only : $defaults->keepMainSubtitleOnly),
            'subtitle_language_mode' => $subtitleLanguageMode,
            'subtitle_languages' => $subtitleLanguages,
            'burn_forced_image_subtitles' => $request->has('burn_forced_image_subtitles')
                ? $request->boolean('burn_forced_image_subtitles')
                : ($existing !== null ? $existing->burn_forced_image_subtitles : $defaults->burnForcedImageSubtitles),
            'drop_ass_subtitles' => $request->has('drop_ass_subtitles')
                ? $request->boolean('drop_ass_subtitles')
                : ($existing !== null ? $existing->drop_ass_subtitles : $defaults->dropAssSubtitles),
            'fix_language_tags' => $request->has('fix_language_tags')
                ? $request->boolean('fix_language_tags')
                : ($existing !== null ? $existing->fix_language_tags : $defaults->fixLanguageTags),
            'arr_tags' => $request->boolean('is_default')
                ? []
                : Profile::normalizeTags($request->input('arr_tags')),
        ];
    }

    /**
     * @param  Collection<int, Profile>  $profiles
     * @return array<int, string>
     */
    private function availableArrTags(Collection $profiles): array
    {
        $movieTags = Movie::query()
            ->whereNotNull('arr_tags')
            ->pluck('arr_tags')
            ->flatten();

        $seriesTags = Series::query()
            ->whereNotNull('arr_tags')
            ->pluck('arr_tags')
            ->flatten();

        $profileTags = $profiles
            ->pluck('arr_tags')
            ->flatten();

        return Profile::normalizeTags(
            $movieTags->concat($seriesTags)->concat($profileTags)->all(),
        );
    }
}

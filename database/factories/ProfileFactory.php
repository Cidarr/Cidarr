<?php

namespace Database\Factories;

use App\Data\PlaybackProfile;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $universal = PlaybackProfile::universal();

        return [
            'name' => fake()->unique()->words(2, true),
            'builtin_key' => null,
            'is_default' => false,
            'container' => $universal->container,
            'video_codec' => $universal->videoCodec,
            'ten_bit' => $universal->tenBit,
            'hdr_mode' => $universal->hdrMode,
            'convert_dv_profile_5' => $universal->convertDvProfile5,
            'max_long_side' => $universal->maxLongSide,
            'max_short_side' => $universal->maxShortSide,
            'max_frame_rate' => $universal->maxFrameRate,
            'video_preset' => $universal->videoPreset,
            'video_crf' => $universal->videoCrf,
            'smart_quality' => $universal->smartQuality,
            'smart_quality_target' => $universal->smartQualityTarget,
            'per_scene_quality' => $universal->perSceneQuality,
            'cloud_encoding' => $universal->cloudEncoding,
            'target_bitrate' => $universal->targetBitrate,
            'limit_max_bitrate' => $universal->limitMaxBitrate,
            'enforce_max_bitrate' => $universal->enforceMaxBitrate,
            'bitrate_ladder' => $universal->bitrateLadder,
            'stereo_bitrate' => $universal->stereoBitrate,
            'surround_bitrate' => $universal->surroundBitrate,
            'audio_mode' => $universal->audioMode,
            'keep_main_audio_only' => $universal->keepMainAudioOnly,
            'drop_commentary' => $universal->dropCommentary,
            'drop_accessibility' => $universal->dropAccessibility,
            'audio_language_mode' => $universal->audioLanguageMode,
            'audio_languages' => $universal->audioLanguages,
            'subtitle_mode' => $universal->subtitleMode,
            'keep_main_subtitle_only' => $universal->keepMainSubtitleOnly,
            'subtitle_language_mode' => $universal->subtitleLanguageMode,
            'subtitle_languages' => $universal->subtitleLanguages,
            'burn_forced_image_subtitles' => $universal->burnForcedImageSubtitles,
            'drop_ass_subtitles' => $universal->dropAssSubtitles,
            'fix_language_tags' => $universal->fixLanguageTags,
        ];
    }
}

<?php

namespace App\Http\Requests\Settings;

use App\Actions\FindOptimalCrf;
use App\Actions\ListHardwareEncoders;
use App\Data\EncodingSettings;
use App\Data\PlaybackProfile;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use App\Enums\HdrMode;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;
use App\Models\Profile;
use App\Support\LanguageCode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProfileRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => Str::trim($this->input('name'))]);
        }

        foreach (['max_long_side', 'max_short_side', 'max_frame_rate', 'smart_quality_min_crf', 'smart_quality_max_crf'] as $nullableField) {
            if ($this->input($nullableField) === '') {
                $this->merge([$nullableField => null]);
            }
        }

        $rawTags = $this->input('arr_tags');

        if (is_string($rawTags) || is_array($rawTags)) {
            $this->merge(['arr_tags' => Profile::normalizeTags($rawTags)]);
        } elseif ($rawTags === null) {
            $this->merge(['arr_tags' => []]);
        }

        $rawLanguages = $this->input('audio_languages');

        if (is_string($rawLanguages) || is_array($rawLanguages)) {
            $this->merge(['audio_languages' => LanguageCode::normalizeList($rawLanguages)]);
        } elseif ($rawLanguages === null) {
            $this->merge(['audio_languages' => []]);
        }

        $rawSubtitleLanguages = $this->input('subtitle_languages');

        if (is_string($rawSubtitleLanguages) || is_array($rawSubtitleLanguages)) {
            $this->merge(['subtitle_languages' => LanguageCode::normalizeList($rawSubtitleLanguages)]);
        } elseif ($rawSubtitleLanguages === null) {
            $this->merge(['subtitle_languages' => []]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(ListHardwareEncoders $listHardwareEncoders): array
    {
        $profile = $this->route('profile');
        $profileId = $profile instanceof Profile ? $profile->id : null;
        $excludeBitrates = Rule::excludeIf(! $this->boolean('limit_max_bitrate') && ! $this->boolean('target_bitrate'));
        $encodesAv1 = VideoCodec::tryFrom($this->string('video_codec')->toString())?->targetCodec() === 'av1';
        $highestCrf = $encodesAv1 ? 63 : 51;
        $highestAutomaticCrf = $encodesAv1 ? FindOptimalCrf::MAX_AV1_CRF : FindOptimalCrf::MAX_CRF;
        $languageMode = $this->string('audio_language_mode', AudioLanguageMode::All->value)->toString();
        $requiresLanguages = in_array($languageMode, [AudioLanguageMode::Keep->value, AudioLanguageMode::Skip->value], true);
        $subtitleMode = $this->string('subtitle_mode', SubtitleMode::Embedded->value)->toString();
        $subtitleLanguageMode = $this->string('subtitle_language_mode', SubtitleLanguageMode::All->value)->toString();
        $requiresSubtitleLanguages = $subtitleMode !== SubtitleMode::Remove->value
            && in_array($subtitleLanguageMode, [SubtitleLanguageMode::Keep->value, SubtitleLanguageMode::Skip->value], true);

        return [
            'name' => [
                'required',
                'string',
                'max:80',
                Rule::unique('profiles', 'name')->ignore($profileId),
            ],
            'is_default' => [
                'required',
                'boolean',
                function (string $attribute, mixed $value, callable $fail) use ($profile): void {
                    if ($profile instanceof Profile && $profile->is_default && ! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                        $fail('Choose another profile as the default before unsetting this one.');
                    }
                },
            ],
            'container' => ['sometimes', 'required', Rule::enum(ContainerFormat::class)],
            'video_codec' => ['sometimes', 'required', Rule::enum(VideoCodec::class)],
            'ten_bit' => ['sometimes', 'boolean'],
            'hdr_mode' => [
                'sometimes',
                'required',
                Rule::enum(HdrMode::class),
                function (string $attribute, mixed $value, callable $fail): void {
                    $codec = $this->string('video_codec', VideoCodec::H264->value)->toString();

                    if ($value === HdrMode::Keep->value && $codec === VideoCodec::H264->value) {
                        $fail('Keeping HDR & Dolby Vision requires H.265 or AV1.');
                    }
                },
            ],
            'convert_dv_profile_5' => ['sometimes', 'boolean'],
            'max_long_side' => ['nullable', 'integer', 'min:320', 'max:7680', 'required_with:max_short_side'],
            'max_short_side' => ['nullable', 'integer', 'min:240', 'max:4320', 'required_with:max_long_side', 'lte:max_long_side'],
            'max_frame_rate' => ['nullable', 'numeric', 'min:15', 'max:240'],
            'video_preset' => ['required', 'string', Rule::in(PlaybackProfile::VIDEO_PRESETS)],
            'video_crf' => ['required', 'integer', 'min:1', "max:{$highestCrf}"],
            'smart_quality' => ['sometimes', 'boolean'],
            'smart_quality_target' => ['sometimes', 'required', 'integer', 'min:80', 'max:99'],
            'smart_quality_min_crf' => ['nullable', 'integer', 'min:1', 'max:'.($this->integer('smart_quality_max_crf') ?: $highestAutomaticCrf)],
            'smart_quality_max_crf' => ['nullable', 'integer', 'min:'.($this->integer('smart_quality_min_crf') ?: FindOptimalCrf::MIN_CRF), "max:{$highestCrf}"],
            'per_scene_quality' => ['sometimes', 'boolean'],
            'cloud_encoding' => ['sometimes', 'boolean'],
            'target_bitrate' => ['sometimes', 'boolean'],
            'limit_max_bitrate' => ['required', 'boolean'],
            'enforce_max_bitrate' => ['sometimes', 'boolean'],
            'max_bitrate_uhd' => [$excludeBitrates, 'required', 'integer', 'min:250', 'max:100000'],
            'max_bitrate_fhd' => [$excludeBitrates, 'required', 'integer', 'min:250', 'max:100000'],
            'max_bitrate_hd' => [$excludeBitrates, 'required', 'integer', 'min:250', 'max:100000'],
            'max_bitrate_sd' => [$excludeBitrates, 'required', 'integer', 'min:250', 'max:100000'],
            'hardware_encoder' => ['nullable', 'string', Rule::in([EncodingSettings::PROCESSOR, ...$listHardwareEncoders->handle()->pluck('value')])],
            'stereo_bitrate' => ['sometimes', 'required', 'integer', 'min:64', 'max:320'],
            'audio_mode' => ['sometimes', 'required', Rule::enum(AudioMode::class)],
            'keep_main_audio_only' => ['sometimes', 'boolean'],
            'drop_commentary' => ['sometimes', 'boolean'],
            'drop_accessibility' => ['sometimes', 'boolean'],
            'audio_language_mode' => ['sometimes', 'required', Rule::enum(AudioLanguageMode::class)],
            'audio_languages' => [
                $requiresLanguages ? 'required' : 'nullable',
                'array',
                ...($requiresLanguages ? ['min:1'] : []),
                'max:50',
            ],
            'audio_languages.*' => ['string', 'regex:/^[a-z]{2,3}$/'],
            'subtitle_mode' => ['sometimes', 'required', Rule::enum(SubtitleMode::class)],
            'keep_main_subtitle_only' => ['sometimes', 'boolean'],
            'subtitle_language_mode' => ['sometimes', 'required', Rule::enum(SubtitleLanguageMode::class)],
            'subtitle_languages' => [
                $requiresSubtitleLanguages ? 'required' : 'nullable',
                'array',
                ...($requiresSubtitleLanguages ? ['min:1'] : []),
                'max:50',
            ],
            'subtitle_languages.*' => ['string', 'regex:/^[a-z]{2,3}$/'],
            'burn_forced_image_subtitles' => ['sometimes', 'boolean'],
            'drop_ass_subtitles' => ['sometimes', 'boolean'],
            'fix_language_tags' => ['sometimes', 'boolean'],
            'arr_tags' => ['nullable', 'array', 'max:50'],
            'arr_tags.*' => ['string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => 'A profile with that name already exists.',
            'hardware_encoder.in' => "Cidarr can't find this graphics card. Reload the page and choose another one.",
            'smart_quality_min_crf.max' => 'The minimum CRF can\'t be higher than :max, the maximum CRF.',
            'smart_quality_max_crf.min' => 'The maximum CRF can\'t be lower than :min, the minimum CRF.',
            'max_short_side.lte' => 'The short side must not exceed the long side.',
            'audio_languages.required' => 'Select at least one language when filtering audio languages.',
            'audio_languages.min' => 'Select at least one language when filtering audio languages.',
            'subtitle_languages.required' => 'Select at least one language when filtering subtitle languages.',
            'subtitle_languages.min' => 'Select at least one language when filtering subtitle languages.',
        ];
    }
}

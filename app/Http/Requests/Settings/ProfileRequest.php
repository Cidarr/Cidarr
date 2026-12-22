<?php

namespace App\Http\Requests\Settings;

use App\Data\PlaybackProfile;
use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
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

        foreach (['max_long_side', 'max_short_side', 'max_frame_rate'] as $nullableField) {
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
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $profile = $this->route('profile');
        $profileId = $profile instanceof Profile ? $profile->id : null;
        $excludeBitrates = Rule::excludeIf(! $this->boolean('limit_max_bitrate'));
        $languageMode = $this->string('audio_language_mode', AudioLanguageMode::All->value)->toString();
        $requiresLanguages = in_array($languageMode, [AudioLanguageMode::Keep->value, AudioLanguageMode::Skip->value], true);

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
            'max_long_side' => ['nullable', 'integer', 'min:320', 'max:7680', 'required_with:max_short_side'],
            'max_short_side' => ['nullable', 'integer', 'min:240', 'max:4320', 'required_with:max_long_side', 'lte:max_long_side'],
            'max_frame_rate' => ['nullable', 'numeric', 'min:15', 'max:240'],
            'video_preset' => ['required', 'string', Rule::in(PlaybackProfile::VIDEO_PRESETS)],
            'video_crf' => ['required', 'integer', 'min:14', 'max:32'],
            'limit_max_bitrate' => ['required', 'boolean'],
            'max_bitrate_uhd' => [$excludeBitrates, 'required', 'integer', 'min:250', 'max:100000'],
            'max_bitrate_fhd' => [$excludeBitrates, 'required', 'integer', 'min:250', 'max:100000'],
            'max_bitrate_hd' => [$excludeBitrates, 'required', 'integer', 'min:250', 'max:100000'],
            'max_bitrate_sd' => [$excludeBitrates, 'required', 'integer', 'min:250', 'max:100000'],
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
            'max_short_side.lte' => 'The short side must not exceed the long side.',
            'audio_languages.required' => 'Select at least one language when filtering audio languages.',
            'audio_languages.min' => 'Select at least one language when filtering audio languages.',
        ];
    }
}

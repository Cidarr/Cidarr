<?php

namespace App\Http\Requests\Settings;

use App\Actions\ListHardwareEncoders;
use App\Data\EncodingSettings;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EncodingSettingsUpdateRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(ListHardwareEncoders $listHardwareEncoders): array
    {
        return [
            'hardware_encoder' => ['required', 'string', Rule::in([EncodingSettings::PROCESSOR, ...$listHardwareEncoders->handle()->pluck('value')])],
            'hardware_decoding' => ['required', 'boolean'],
            'hardware_filters' => ['required', 'boolean'],
            'processor_threads' => ['nullable', 'integer', 'min:1'],
            'cloud_fallback' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'hardware_encoder.in' => "Cidarr can't find this graphics card. Reload the page and choose another one.",
        ];
    }
}

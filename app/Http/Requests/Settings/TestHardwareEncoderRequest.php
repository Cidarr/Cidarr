<?php

namespace App\Http\Requests\Settings;

use App\Actions\ListHardwareEncoders;
use App\Data\HardwareEncoder;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TestHardwareEncoderRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(ListHardwareEncoders $listHardwareEncoders): array
    {
        return [
            'hardware_encoder' => ['required', 'string', Rule::in($listHardwareEncoders->handle()->pluck('value'))],
            'hardware_decoding' => ['sometimes', 'boolean'],
            'hardware_filters' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['hardware_encoder.in' => "Cidarr can't find this graphics card. Reload the page and choose another one."];
    }

    public function hardwareEncoder(): HardwareEncoder
    {
        return HardwareEncoder::fromString(
            $this->string('hardware_encoder')->toString(),
            $this->boolean('hardware_decoding'),
            $this->boolean('hardware_filters'),
        ) ?? abort(422);
    }
}

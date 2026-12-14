<?php

namespace App\Http\Requests\Settings;

use App\Enums\ArrType;
use App\Models\ArrConnection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ArrConnectionRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $connection = $this->route('arrConnection');
        $type = $this->route('type');

        return [
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('arr_connections')
                    ->where('type', $type instanceof ArrType ? $type->value : $type)
                    ->ignore($connection instanceof ArrConnection ? $connection : null),
            ],
            'url' => ['required', 'url:http,https', 'max:255'],
            'cidarr_url' => ['nullable', 'url:http,https', 'max:255'],
            'api_key' => [Rule::requiredIf(! $connection instanceof ArrConnection), 'nullable', 'string', 'max:100'],
            'enabled' => ['required', 'boolean'],
            'setup_webhook' => ['sometimes', 'boolean'],
            'update_webhook' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'url' => 'URL',
            'cidarr_url' => 'Cidarr URL',
            'api_key' => 'API key',
        ];
    }
}

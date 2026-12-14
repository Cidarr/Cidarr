<?php

namespace App\Http\Requests\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MediaManagementSettingsUpdateRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'require_approval' => ['sometimes', 'required', 'boolean'],
            'recycle_bin' => ['required', 'boolean'],
            'recycle_bin_cleanup_days' => [
                Rule::excludeIf(! $this->boolean('recycle_bin')),
                'required',
                'integer',
                'min:0',
                'max:3650',
            ],
            'skip_free_space_check' => ['required', 'boolean'],
            'minimum_free_space_mb' => [
                Rule::excludeIf($this->boolean('skip_free_space_check')),
                'required',
                'integer',
                'min:0',
                'max:1048576',
            ],
            'preserve_file_date' => ['sometimes', 'required', 'boolean'],
            'set_permissions' => ['sometimes', 'required', 'boolean'],
            'chmod_file' => [
                Rule::excludeIf(! $this->boolean('set_permissions')),
                'sometimes',
                'required',
                'string',
                'regex:/^[0-7]{3,4}$/',
            ],
            'chown_group' => [
                Rule::excludeIf(! $this->boolean('set_permissions')),
                'sometimes',
                'nullable',
                'string',
                'max:64',
                'regex:/^[a-zA-Z0-9._-]+$/',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'chmod_file.regex' => 'Enter a 3- or 4-digit octal mode like 0664.',
            'chown_group.regex' => 'Enter a valid group name or numeric GID (letters, numbers, dots, hyphens, or underscores).',
        ];
    }
}

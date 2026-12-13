<?php

namespace App\Http\Requests\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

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
            'recycle_bin_cleanup_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'skip_free_space_check' => ['required', 'boolean'],
            'minimum_free_space_mb' => ['required', 'integer', 'min:0', 'max:1048576'],
            'preserve_file_date' => ['sometimes', 'required', 'boolean'],
            'set_permissions' => ['sometimes', 'required', 'boolean'],
            'chmod_file' => ['sometimes', 'required', 'string', 'regex:/^[0-7]{3,4}$/'],
            'chown_group' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9._-]+$/'],
        ];
    }
}

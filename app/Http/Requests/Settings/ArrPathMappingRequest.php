<?php

namespace App\Http\Requests\Settings;

use App\Actions\MapArrPath;
use App\Enums\ArrType;
use App\Models\ArrPathMapping;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;

class ArrPathMappingRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'remote_path' => is_string($this->input('remote_path')) ? MapArrPath::normalize($this->input('remote_path')) : $this->input('remote_path'),
            'local_path' => is_string($this->input('local_path')) ? MapArrPath::normalize($this->input('local_path')) : $this->input('local_path'),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $mapping = $this->route('arrPathMapping');
        $type = $this->route('type');
        $typeValue = $type instanceof ArrType ? $type->value : $type;

        return [
            'arr_connection_id' => [
                'required',
                'integer',
                Rule::exists('arr_connections', 'id')->where('type', $typeValue),
            ],
            'remote_path' => [
                'required',
                'string',
                'max:255',
                'starts_with:/',
                Rule::unique('arr_path_mappings')
                    ->where('arr_connection_id', $this->integer('arr_connection_id'))
                    ->ignore($mapping instanceof ArrPathMapping ? $mapping : null),
            ],
            'local_path' => [
                'required',
                'string',
                'max:255',
                'starts_with:/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    if ($value === '/') {
                        $fail('Local Path cannot be the root directory.');

                        return;
                    }

                    if (! File::isDirectory($value)) {
                        $fail("Folder \"{$value}\" does not exist inside Cidarr. Check your Docker volume mounts.");
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'arr_connection_id' => 'connection',
            'remote_path' => 'Remote Path',
            'local_path' => 'Local Path',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'remote_path.starts_with' => 'Remote Path must be an absolute path starting with /.',
            'remote_path.unique' => 'A mapping for this Remote Path already exists on this connection.',
            'local_path.starts_with' => 'Local Path must be an absolute path starting with /.',
        ];
    }
}

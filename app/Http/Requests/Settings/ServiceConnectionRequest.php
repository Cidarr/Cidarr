<?php

namespace App\Http\Requests\Settings;

use App\Data\MediaServerSettings;
use App\Data\S3Settings;
use App\Enums\S3Provider;
use App\Enums\ScheduleMode;
use App\Enums\ServiceConnectionType;
use App\Models\ArrConnection;
use App\Models\ServiceConnection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ServiceConnectionRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->typeRules(),
            'name' => ['required', 'string', 'max:100', Rule::unique('service_connections')->ignore($this->existingConnection())],
            'enabled' => ['required', 'boolean'],
            ...($this->connectionType()?->isMediaServer() ? $this->mediaServerRules() : $this->onlineStorageRules()),
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function onlineStorageRules(): array
    {
        $isDaily = $this->input('settings.upload_mode') === ScheduleMode::Daily->value;

        return [
            ...collect(ServiceConnection::TRIGGERS)->mapWithKeys(fn (string $trigger): array => [$trigger => ['required', 'boolean']])->all(),
            ...$this->storageRules(),
            'settings.profile_ids' => ['required', 'array', 'min:1'],
            'settings.profile_ids.*' => ['integer', 'exists:profiles,id'],
            'settings.arr_connection_ids' => [Rule::requiredIf(fn (): bool => ArrConnection::query()->exists()), 'array'],
            'settings.arr_connection_ids.*' => ['integer', 'exists:arr_connections,id'],
            'settings.max_resolution' => ['nullable', 'integer', Rule::in([1080, 720])],
            'settings.storage_limit_gb' => ['required', 'integer', 'min:0', 'max:10000000'],
            'settings.subtitles' => ['required', 'boolean'],
            'settings.metadata' => ['required', 'boolean'],
            'settings.upload_mode' => ['required', Rule::enum(ScheduleMode::class)->only([ScheduleMode::Always, ScheduleMode::Daily])],
            'settings.upload_hours.start' => [Rule::excludeIf(! $isDaily), 'required', 'date_format:H:i'],
            'settings.upload_hours.end' => [Rule::excludeIf(! $isDaily), 'required', 'date_format:H:i'],
            'settings.speed_limit_mb' => ['required', 'integer', 'min:0', 'max:100000'],
            'settings.parallel_uploads' => ['required', 'integer', 'min:1', 'max:8'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'settings.bucket.regex' => 'Enter only the name of the bucket, such as my-library.',
            'settings.folder.not_regex' => 'Enter a folder without "..", such as movies/universal.',
            'settings.region.regex' => 'Enter a region such as eu-central-1.',
            'settings.profile_ids.required' => 'Choose at least one profile.',
            'settings.arr_connection_ids.required' => 'Choose at least one library.',
            'settings.secret_key.required' => 'Enter the Secret Access Key.',
            'settings.api_key.required' => $this->connectionType() === ServiceConnectionType::Plex ? 'Sign in with Plex first.' : 'Enter the API key.',
            'settings.map_from.required_with' => 'Fill in both Map Paths fields, or leave both empty.',
            'settings.map_to.required_with' => 'Fill in both Map Paths fields, or leave both empty.',
            'settings.upload_hours.*.required' => 'Enter a time like 22:00.',
            'settings.upload_hours.*.date_format' => 'Enter a time like 22:00.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'settings.url' => 'URL',
            'settings.api_key' => 'API key',
            'settings.map_from' => 'Map Paths From',
            'settings.map_to' => 'Map Paths To',
            'settings.provider' => 'provider',
            'settings.endpoint' => 'endpoint',
            'settings.region' => 'region',
            'settings.bucket' => 'bucket',
            'settings.access_key' => 'Access Key ID',
            'settings.folder' => 'folder',
            'settings.max_resolution' => 'maximum resolution',
            'settings.storage_limit_gb' => 'storage limit',
            'settings.speed_limit_mb' => 'speed limit',
            'settings.parallel_uploads' => 'uploads at once',
        ];
    }

    public function s3Settings(): S3Settings
    {
        $settings = $this->safe()->array('settings');

        return S3Settings::fromArray([
            ...$settings,
            'secret_key' => $settings['secret_key'] ?? $this->existingConnection()?->s3Settings()->secretKey,
        ]);
    }

    public function mediaServerSettings(): MediaServerSettings
    {
        $settings = $this->safe()->array('settings');

        return MediaServerSettings::fromArray([
            ...$settings,
            'api_key' => $settings['api_key'] ?? $this->existingConnection()?->mediaServerSettings()->apiKey,
        ]);
    }

    public function connectionType(): ?ServiceConnectionType
    {
        return $this->enum('type', ServiceConnectionType::class);
    }

    protected function existingConnection(): ?ServiceConnection
    {
        $connection = $this->route('serviceConnection');

        return $connection instanceof ServiceConnection ? $connection : null;
    }

    /**
     * @return array<string, array<mixed>>
     */
    protected function typeRules(): array
    {
        $type = $this->existingConnection()?->type;

        return [
            'type' => ['required', $type === null ? Rule::enum(ServiceConnectionType::class) : Rule::in([$type->value])],
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    protected function mediaServerRules(): array
    {
        return [
            'settings' => ['required', 'array'],
            'settings.url' => ['required', 'url:http,https', 'max:255'],
            'settings.api_key' => [Rule::requiredIf($this->existingConnection() === null), 'nullable', 'string', 'max:255'],
            'settings.map_from' => ['required_with:settings.map_to', 'nullable', 'string', 'max:255'],
            'settings.map_to' => ['required_with:settings.map_from', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    protected function storageRules(): array
    {
        $provider = $this->enum('settings.provider', S3Provider::class);

        return [
            'settings' => ['required', 'array'],
            'settings.provider' => ['required', Rule::enum(S3Provider::class)],
            'settings.endpoint' => [Rule::excludeIf(! ($provider?->needsEndpoint() ?? false)), 'required', 'url:http,https', 'max:255'],
            'settings.region' => match ($provider) {
                S3Provider::Hetzner => ['required', Rule::in(S3Settings::HETZNER_LOCATIONS)],
                S3Provider::Aws => ['required', 'string', 'max:50', 'regex:/^[a-z0-9-]+$/'],
                S3Provider::Other => ['nullable', 'string', 'max:50', 'regex:/^[a-zA-Z0-9-]+$/'],
                default => ['exclude'],
            },
            'settings.bucket' => ['required', 'string', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9._-]{1,61}[a-zA-Z0-9]$/'],
            'settings.access_key' => ['required', 'string', 'max:255'],
            'settings.secret_key' => [Rule::requiredIf($this->existingConnection() === null), 'nullable', 'string', 'max:255'],
            'settings.folder' => ['nullable', 'string', 'max:255', 'not_regex:/(^|[\/\\\\])\.\.([\/\\\\]|$)/'],
            'settings.path_style' => ['required', 'boolean'],
        ];
    }
}

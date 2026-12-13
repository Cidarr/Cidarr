<?php

namespace App\Data;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class HostSettings
{
    public const string INSTANCE_NAME = 'instance_name';

    public const string APPLICATION_URL = 'application_url';

    public const string DEFAULT_INSTANCE_NAME = 'Cidarr';

    public function __construct(
        public string $instanceName,
        public ?string $applicationUrl,
    ) {}

    public static function current(): self
    {
        $values = Setting::query()
            ->whereIn('key', [
                self::INSTANCE_NAME,
                self::APPLICATION_URL,
            ])
            ->pluck('value', 'key');

        $instanceName = trim((string) ($values->get(self::INSTANCE_NAME) ?? ''));
        $applicationUrl = trim((string) ($values->get(self::APPLICATION_URL) ?? ''));

        return new self(
            instanceName: $instanceName !== '' ? $instanceName : self::DEFAULT_INSTANCE_NAME,
            applicationUrl: $applicationUrl !== '' ? Str::rtrim($applicationUrl, '/') : null,
        );
    }

    public function save(): void
    {
        $instanceName = trim($this->instanceName);
        $applicationUrl = $this->applicationUrl !== null ? Str::rtrim(trim($this->applicationUrl), '/') : '';

        DB::transaction(function () use ($instanceName, $applicationUrl): void {
            Setting::write(
                self::INSTANCE_NAME,
                $instanceName !== '' ? $instanceName : self::DEFAULT_INSTANCE_NAME,
            );

            if ($applicationUrl !== '') {
                Setting::write(self::APPLICATION_URL, $applicationUrl);
            } else {
                Setting::forget(self::APPLICATION_URL);
            }
        });
    }

    /**
     * @return array{instanceName: string, applicationUrl: string}
     */
    public function toArray(): array
    {
        return [
            'instanceName' => $this->instanceName,
            'applicationUrl' => $this->applicationUrl ?? '',
        ];
    }
}

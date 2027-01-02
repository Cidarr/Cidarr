<?php

namespace App\Data;

use App\Models\Setting;
use App\Support\CloudEncoder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final readonly class EncodingSettings
{
    public const string HARDWARE_ENCODER = 'hardware_encoder';

    public const string HARDWARE_DECODING = 'hardware_decoding';

    public const string HARDWARE_FILTERS = 'hardware_filters';

    public const string PROCESSOR_THREADS = 'processor_threads';

    public const string CLOUD_TOKEN = 'cloud_token';

    public const string CLOUD_URL = 'cloud_url';

    public const string CLOUD_API_KEY = 'cloud_api_key';

    public const string CLOUD_FALLBACK = 'cloud_fallback';

    public const string PROCESSOR = 'none';

    public function __construct(
        public string $hardwareEncoder = self::PROCESSOR,
        public bool $hardwareDecoding = false,
        public bool $hardwareFilters = false,
        public ?int $processorThreads = null,
        #[\SensitiveParameter] public string $cloudToken = '',
        public string $cloudUrl = '',
        #[\SensitiveParameter] public string $cloudApiKey = '',
        public bool $cloudFallback = false,
    ) {}

    public static function current(): self
    {
        $values = Setting::query()->whereIn('key', [self::HARDWARE_ENCODER, self::HARDWARE_DECODING, self::HARDWARE_FILTERS, self::PROCESSOR_THREADS, self::CLOUD_TOKEN, self::CLOUD_URL, self::CLOUD_API_KEY, self::CLOUD_FALLBACK])->pluck('value', 'key');

        $processorThreads = $values->get(self::PROCESSOR_THREADS);

        return new self(
            hardwareEncoder: $values->get(self::HARDWARE_ENCODER) ?? self::PROCESSOR,
            hardwareDecoding: $values->get(self::HARDWARE_DECODING) === '1',
            hardwareFilters: $values->get(self::HARDWARE_FILTERS) === '1',
            processorThreads: $processorThreads === null ? null : (int) $processorThreads,
            cloudToken: self::decrypt($values->get(self::CLOUD_TOKEN)),
            cloudUrl: (string) $values->get(self::CLOUD_URL),
            cloudApiKey: self::decrypt($values->get(self::CLOUD_API_KEY)),
            cloudFallback: $values->get(self::CLOUD_FALLBACK) === '1',
        );
    }

    public function save(): void
    {
        DB::transaction(function (): void {
            Setting::write(self::HARDWARE_ENCODER, $this->hardwareEncoder);
            Setting::write(self::HARDWARE_DECODING, $this->hardwareDecoding ? '1' : '0');
            Setting::write(self::HARDWARE_FILTERS, $this->hardwareFilters ? '1' : '0');
            Setting::write(self::PROCESSOR_THREADS, $this->processorThreads === null ? null : (string) $this->processorThreads);
            Setting::write(self::CLOUD_FALLBACK, $this->cloudFallback ? '1' : '0');
        });
    }

    public static function saveCloudToken(#[\SensitiveParameter] string $token): void
    {
        Setting::write(self::CLOUD_TOKEN, Crypt::encryptString($token));
    }

    public static function saveCloudWorker(string $url, #[\SensitiveParameter] string $apiKey): void
    {
        DB::transaction(function () use ($url, $apiKey): void {
            Setting::write(self::CLOUD_URL, $url);
            Setting::write(self::CLOUD_API_KEY, Crypt::encryptString($apiKey));
        });
    }

    public static function forgetCloud(): void
    {
        Setting::query()->whereKey([self::CLOUD_TOKEN, self::CLOUD_URL, self::CLOUD_API_KEY])->delete();
    }

    public function usesCloud(): bool
    {
        return $this->cloudToken !== '';
    }

    public function encodesInCloud(PlaybackProfile $profile): bool
    {
        return $profile->perSceneQuality && $profile->cloudEncoding && $this->usesCloud();
    }

    public function cloudEncoder(): CloudEncoder
    {
        return new CloudEncoder($this->cloudUrl, $this->cloudApiKey);
    }

    public function encoderFor(PlaybackProfile $profile): ?HardwareEncoder
    {
        if ($this->encodesInCloud($profile)) {
            return null;
        }

        return HardwareEncoder::fromString($profile->hardwareEncoder ?? $this->hardwareEncoder, $this->hardwareDecoding, $this->hardwareFilters);
    }

    private static function decrypt(#[\SensitiveParameter] ?string $value): string
    {
        return rescue(fn (): string => Crypt::decryptString((string) $value), '', report: false);
    }
}

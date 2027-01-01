<?php

namespace App\Data;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

final readonly class EncodingSettings
{
    public const string HARDWARE_ENCODER = 'hardware_encoder';

    public const string HARDWARE_DECODING = 'hardware_decoding';

    public const string HARDWARE_FILTERS = 'hardware_filters';

    public const string PROCESSOR = 'none';

    public function __construct(
        public string $hardwareEncoder = self::PROCESSOR,
        public bool $hardwareDecoding = false,
        public bool $hardwareFilters = false,
    ) {}

    public static function current(): self
    {
        $values = Setting::query()->whereIn('key', [self::HARDWARE_ENCODER, self::HARDWARE_DECODING, self::HARDWARE_FILTERS])->pluck('value', 'key');

        return new self(
            hardwareEncoder: $values->get(self::HARDWARE_ENCODER) ?? self::PROCESSOR,
            hardwareDecoding: $values->get(self::HARDWARE_DECODING) === '1',
            hardwareFilters: $values->get(self::HARDWARE_FILTERS) === '1',
        );
    }

    public function save(): void
    {
        DB::transaction(function (): void {
            Setting::write(self::HARDWARE_ENCODER, $this->hardwareEncoder);
            Setting::write(self::HARDWARE_DECODING, $this->hardwareDecoding ? '1' : '0');
            Setting::write(self::HARDWARE_FILTERS, $this->hardwareFilters ? '1' : '0');
        });
    }

    public function encoderFor(PlaybackProfile $profile): ?HardwareEncoder
    {
        return HardwareEncoder::fromString($profile->hardwareEncoder ?? $this->hardwareEncoder, $this->hardwareDecoding, $this->hardwareFilters);
    }
}

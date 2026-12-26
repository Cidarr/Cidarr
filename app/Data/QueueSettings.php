<?php

namespace App\Data;

use App\Models\Setting;

final readonly class QueueSettings
{
    public const string PAUSED = 'queue_paused';

    public function __construct(public bool $paused) {}

    public static function current(): self
    {
        return new self(paused: Setting::read(self::PAUSED) === '1');
    }

    public function holdsConversions(): bool
    {
        return $this->paused || ! ConversionSchedule::current()->isOpen();
    }

    public function save(): void
    {
        Setting::write(self::PAUSED, $this->paused ? '1' : '0');
    }
}

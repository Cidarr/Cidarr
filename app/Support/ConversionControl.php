<?php

namespace App\Support;

use App\Data\QueueSettings;
use App\Exceptions\ConversionCancelled;
use App\Models\Conversion;

final readonly class ConversionControl
{
    public function __construct(private Conversion $conversion) {}

    public function shouldPause(): bool
    {
        if (Conversion::query()->whereKey($this->conversion->id)->value('cancel_requested')) {
            throw new ConversionCancelled;
        }

        return QueueSettings::current()->holdsConversions();
    }

    public function recordPause(): void
    {
        $this->conversion->update(['paused_at' => now()]);
    }

    public function recordResume(): void
    {
        $this->conversion->update([
            'paused_seconds' => (int) round($this->conversion->totalPausedSeconds()),
            'paused_at' => null,
        ]);
    }
}

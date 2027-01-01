<?php

namespace App\Support;

use App\Data\ConversionSchedule;
use App\Data\QueueSettings;
use App\Enums\ConversionStatus;
use App\Exceptions\ConversionCancelled;
use App\Models\Conversion;

final readonly class ConversionControl
{
    public function __construct(private Conversion $conversion) {}

    public function shouldPause(): bool
    {
        $current = Conversion::query()->findOrFail($this->conversion->id, ['id', 'cancel_requested', 'convert_now', 'paused_at', 'steps', 'checks']);

        if ($current->cancel_requested) {
            throw new ConversionCancelled;
        }

        return QueueSettings::current()->paused
            || (! $current->convert_now && ! ConversionSchedule::current()->isOpen())
            || ($current->paused_at !== null && $current->reencodesVideo() && $this->anotherGoesFirst($current));
    }

    private function anotherGoesFirst(Conversion $current): bool
    {
        return Conversion::query()
            ->whereKeyNot($current->id)
            ->whereIn('status', ConversionStatus::running())
            ->get(['id', 'convert_now', 'paused_at', 'steps', 'checks'])
            ->filter(fn (Conversion $other): bool => $other->reencodesVideo())
            ->contains(fn (Conversion $other): bool => $other->paused_at === null
                || [$other->convert_now, -$other->id] > [$current->convert_now, -$current->id]);
    }

    public function pausedSeconds(): float
    {
        return $this->conversion->totalPausedSeconds();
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

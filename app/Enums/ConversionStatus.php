<?php

namespace App\Enums;

enum ConversionStatus: string
{
    case Queued = 'queued';
    case Sampling = 'sampling';
    case Converting = 'converting';
    case Verifying = 'verifying';
    case Replacing = 'replacing';
    case Done = 'done';
    case Skipped = 'skipped';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /**
     * @return array<int, self>
     */
    public static function active(): array
    {
        return [self::Queued, ...self::running()];
    }

    /**
     * @return array<int, self>
     */
    public static function running(): array
    {
        return [self::Sampling, self::Converting, self::Verifying, self::Replacing];
    }

    /**
     * @return array<int, self>
     */
    public static function finished(): array
    {
        return [self::Done, self::Skipped, self::Failed, self::Cancelled];
    }

    public function isActive(): bool
    {
        return in_array($this, self::active(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Sampling => 'Sampling',
            self::Converting => 'Converting',
            self::Verifying => 'Verifying',
            self::Replacing => 'Replacing',
            self::Done => 'Done',
            self::Skipped => 'Already matches profile',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
        };
    }
}

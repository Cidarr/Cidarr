<?php

namespace App\Enums;

use App\Models\Setting;
use Illuminate\Support\Facades\Log;

enum LogLevel: string
{
    case Debug = 'debug';
    case Info = 'info';
    case Warning = 'warning';

    private const string SETTING = 'log_level';

    public const string RETENTION_DAYS_SETTING = 'log_retention_days';

    public const int DEFAULT_RETENTION_DAYS = 14;

    public static function current(): self
    {
        return self::tryFrom((string) Setting::read(self::SETTING)) ?? self::Debug;
    }

    public static function retentionDays(): int
    {
        return self::parseRetentionDays(Setting::read(self::RETENTION_DAYS_SETTING));
    }

    public static function saveRetentionDays(int $days): void
    {
        $clamped = max(1, min(365, $days));

        Setting::write(self::RETENTION_DAYS_SETTING, (string) $clamped);
        self::configureChannels(self::current(), $clamped);
        self::resetResolvedChannels();
    }

    public function save(): void
    {
        Setting::write(self::SETTING, $this->value);
        $this->apply();
    }

    public static function forget(): void
    {
        Setting::forget(self::SETTING);
        self::Debug->apply();
    }

    public static function applyFromSettings(): void
    {
        $values = Setting::query()
            ->whereIn('key', [self::SETTING, self::RETENTION_DAYS_SETTING])
            ->pluck('value', 'key');

        $level = self::tryFrom((string) ($values->get(self::SETTING) ?? '')) ?? self::Debug;
        $retentionDays = self::parseRetentionDays($values->get(self::RETENTION_DAYS_SETTING));

        self::configureChannels($level, $retentionDays);
    }

    public function apply(): void
    {
        self::configureChannels($this, self::retentionDays());
        self::resetResolvedChannels();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->map(fn (self $case): array => ['value' => $case->value, 'label' => $case->label()])
            ->all();
    }

    public function label(): string
    {
        return match ($this) {
            self::Info => 'Info',
            self::Debug => 'Debug',
            self::Warning => 'Warning',
        };
    }

    private static function parseRetentionDays(mixed $value): int
    {
        return is_numeric($value)
            ? max(1, min(365, (int) $value))
            : self::DEFAULT_RETENTION_DAYS;
    }

    private static function configureChannels(self $level, int $retentionDays): void
    {
        config([
            'logging.channels.daily.level' => $level->value,
            'logging.channels.daily.max_files' => $retentionDays,
            'logging.channels.stderr.level' => $level->value,
        ]);
    }

    private static function resetResolvedChannels(): void
    {
        if (! app()->resolved('log')) {
            return;
        }

        Log::forgetChannel('stack');
        Log::forgetChannel('daily');
        Log::forgetChannel('stderr');
    }
}

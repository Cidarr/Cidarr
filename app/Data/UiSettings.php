<?php

namespace App\Data;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

final readonly class UiSettings
{
    public const string SHORT_DATE_FORMAT = 'ui_short_date_format';

    public const string LONG_DATE_FORMAT = 'ui_long_date_format';

    public const string TIME_FORMAT = 'ui_time_format';

    public const string SHOW_RELATIVE_DATES = 'ui_show_relative_dates';

    public const string DEFAULT_SHORT_DATE_FORMAT = 'MMM D YYYY';

    public const string DEFAULT_LONG_DATE_FORMAT = 'dddd, MMMM D YYYY';

    public const string DEFAULT_TIME_FORMAT = 'h(:mm)a';

    /** @var array<string, string> */
    public const array SHORT_DATE_FORMATS = [
        'MMM D YYYY' => 'Mar 25 2026',
        'DD MMM YYYY' => '25 Mar 2026',
        'MM/D/YYYY' => '03/25/2026',
        'MM/DD/YYYY' => '03/25/2026',
        'DD/MM/YYYY' => '25/03/2026',
        'YYYY-MM-DD' => '2026-03-25',
    ];

    /** @var array<string, string> */
    public const array LONG_DATE_FORMATS = [
        'dddd, MMMM D YYYY' => 'Wednesday, March 25, 2026',
        'dddd, D MMMM YYYY' => 'Wednesday, 25 March, 2026',
    ];

    /** @var array<string, string> */
    public const array TIME_FORMATS = [
        'h(:mm)a' => '5pm / 5:30pm',
        'HH:mm' => '17:00 / 17:30',
    ];

    /** @var array<string, string> */
    public const array TIME_FORMAT_HINTS = [
        'h(:mm)a' => '12-hour',
        'HH:mm' => '24-hour',
    ];

    public function __construct(
        public string $shortDateFormat,
        public string $longDateFormat,
        public string $timeFormat,
        public bool $showRelativeDates,
    ) {}

    public static function current(): self
    {
        $values = Setting::query()
            ->whereIn('key', [
                self::SHORT_DATE_FORMAT,
                self::LONG_DATE_FORMAT,
                self::TIME_FORMAT,
                self::SHOW_RELATIVE_DATES,
            ])
            ->pluck('value', 'key');

        $short = (string) ($values->get(self::SHORT_DATE_FORMAT) ?? '');
        $long = (string) ($values->get(self::LONG_DATE_FORMAT) ?? '');
        $time = (string) ($values->get(self::TIME_FORMAT) ?? '');
        $relative = $values->get(self::SHOW_RELATIVE_DATES);

        return new self(
            shortDateFormat: array_key_exists($short, self::SHORT_DATE_FORMATS)
                ? $short
                : self::DEFAULT_SHORT_DATE_FORMAT,
            longDateFormat: array_key_exists($long, self::LONG_DATE_FORMATS)
                ? $long
                : self::DEFAULT_LONG_DATE_FORMAT,
            timeFormat: array_key_exists($time, self::TIME_FORMATS)
                ? $time
                : self::DEFAULT_TIME_FORMAT,
            showRelativeDates: $relative === null ? true : $relative === '1',
        );
    }

    public function save(): void
    {
        DB::transaction(function (): void {
            Setting::write(self::SHORT_DATE_FORMAT, $this->shortDateFormat);
            Setting::write(self::LONG_DATE_FORMAT, $this->longDateFormat);
            Setting::write(self::TIME_FORMAT, $this->timeFormat);
            Setting::write(self::SHOW_RELATIVE_DATES, $this->showRelativeDates ? '1' : '0');
        });
    }

    /**
     * @return array<int, array{value: string, label: string, hint: string}>
     */
    public static function shortDateFormatOptions(): array
    {
        return self::formatOptions(self::SHORT_DATE_FORMATS);
    }

    /**
     * @return array<int, array{value: string, label: string, hint: string}>
     */
    public static function longDateFormatOptions(): array
    {
        return self::formatOptions(self::LONG_DATE_FORMATS);
    }

    /**
     * @return array<int, array{value: string, label: string, hint: string}>
     */
    public static function timeFormatOptions(): array
    {
        return self::formatOptions(self::TIME_FORMATS, self::TIME_FORMAT_HINTS);
    }

    /**
     * @return array{shortDateFormat: string, longDateFormat: string, timeFormat: string, showRelativeDates: bool}
     */
    public function toArray(): array
    {
        return [
            'shortDateFormat' => $this->shortDateFormat,
            'longDateFormat' => $this->longDateFormat,
            'timeFormat' => $this->timeFormat,
            'showRelativeDates' => $this->showRelativeDates,
        ];
    }

    /**
     * @param  array<string, string>  $formats
     * @param  array<string, string>  $hints
     * @return array<int, array{value: string, label: string, hint: string}>
     */
    private static function formatOptions(array $formats, array $hints = []): array
    {
        return collect($formats)
            ->map(fn (string $label, string $value): array => [
                'value' => $value,
                'label' => $label,
                'hint' => $hints[$value] ?? $value,
            ])
            ->values()
            ->all();
    }
}

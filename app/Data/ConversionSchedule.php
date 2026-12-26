<?php

namespace App\Data;

use App\Enums\ScheduleMode;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;

final readonly class ConversionSchedule
{
    public const string SETTING = 'conversion_schedule';

    public const array DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const int DAYS_TO_SEARCH = 14;

    /**
     * @param  Collection<string, array{enabled: bool, hours: ConversionHours}>  $weekly
     */
    public function __construct(
        public ScheduleMode $mode,
        public ConversionHours $daily,
        public Collection $weekly,
    ) {}

    public static function current(): self
    {
        $saved = Setting::read(self::SETTING);

        return self::fromArray($saved !== null
            ? json_decode($saved, true, flags: JSON_THROW_ON_ERROR)
            : ['weekly' => collect(self::DAYS)->mapWithKeys(fn (string $day): array => [$day => ['enabled' => true]])->all()]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        $values = new Fluent($values);
        $hours = fn (string $key): ConversionHours => new ConversionHours(
            start: $values->string("{$key}.start", ConversionHours::DEFAULT_START)->toString(),
            end: $values->string("{$key}.end", ConversionHours::DEFAULT_END)->toString(),
        );

        return new self(
            mode: $values->enum('mode', ScheduleMode::class) ?? ScheduleMode::Always,
            daily: $hours('daily'),
            weekly: collect(self::DAYS)->mapWithKeys(fn (string $day): array => [$day => [
                'enabled' => $values->boolean("weekly.{$day}.enabled"),
                'hours' => $hours("weekly.{$day}"),
            ]]),
        );
    }

    public static function timezone(): string
    {
        return config()->string('app.schedule_timezone');
    }

    public function save(): void
    {
        Setting::write(self::SETTING, json_encode($this->toArray(), JSON_THROW_ON_ERROR));
    }

    public function isOpen(): bool
    {
        if ($this->mode === ScheduleMode::Always) {
            return true;
        }

        $now = CarbonImmutable::now(self::timezone());
        $today = $now->startOfDay();

        return collect([$today->subDay(), $today])
            ->contains(fn (CarbonImmutable $day): bool => $this->hoursOn($day)?->contain($now, $day) ?? false);
    }

    public function opensAt(): ?CarbonImmutable
    {
        if ($this->isOpen()) {
            return null;
        }

        $now = CarbonImmutable::now(self::timezone());

        return collect(range(0, self::DAYS_TO_SEARCH))
            ->map(fn (int $offset): CarbonImmutable => $now->startOfDay()->addDays($offset))
            ->reject(fn (CarbonImmutable $day): bool => $this->hoursOn($day)?->areSkippedOn($day) ?? true)
            ->map(fn (CarbonImmutable $day): ?CarbonImmutable => $this->hoursOn($day)?->startsAt($day))
            ->first(fn (?CarbonImmutable $start): bool => $start?->gt($now) ?? false);
    }

    /**
     * @return array{mode: string, daily: array{start: string, end: string}, weekly: array<string, array{enabled: bool, start: string, end: string}>}
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode->value,
            'daily' => $this->daily->toArray(),
            'weekly' => $this->weekly
                ->map(fn (array $day): array => ['enabled' => $day['enabled'], ...$day['hours']->toArray()])
                ->all(),
        ];
    }

    private function hoursOn(CarbonImmutable $day): ?ConversionHours
    {
        if ($this->mode === ScheduleMode::Daily) {
            return $this->daily;
        }

        $hours = $this->weekly->get(self::DAYS[$day->dayOfWeekIso - 1]);

        return $hours !== null && $hours['enabled'] ? $hours['hours'] : null;
    }
}

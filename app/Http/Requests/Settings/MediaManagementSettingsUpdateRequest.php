<?php

namespace App\Http\Requests\Settings;

use App\Data\ConversionSchedule;
use App\Enums\QueueOrder;
use App\Enums\ScheduleMode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class MediaManagementSettingsUpdateRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'require_approval' => ['sometimes', 'required', 'boolean'],
            'queue_order' => ['sometimes', 'required', Rule::enum(QueueOrder::class)],
            'recycle_bin' => ['required', 'boolean'],
            'recycle_bin_cleanup_days' => [
                Rule::excludeIf(! $this->boolean('recycle_bin')),
                'required',
                'integer',
                'min:0',
                'max:3650',
            ],
            'skip_free_space_check' => ['required', 'boolean'],
            'minimum_free_space_mb' => [
                Rule::excludeIf($this->boolean('skip_free_space_check')),
                'required',
                'integer',
                'min:0',
                'max:1048576',
            ],
            'preserve_file_date' => ['sometimes', 'required', 'boolean'],
            'set_permissions' => ['sometimes', 'required', 'boolean'],
            'chmod_file' => [
                Rule::excludeIf(! $this->boolean('set_permissions')),
                'sometimes',
                'required',
                'string',
                'regex:/^[0-7]{3,4}$/',
            ],
            'chown_group' => [
                Rule::excludeIf(! $this->boolean('set_permissions')),
                'sometimes',
                'nullable',
                'string',
                'max:64',
                'regex:/^[a-zA-Z0-9._-]+$/',
            ],
            'allow_force_reencode' => ['sometimes', 'required', 'boolean'],
            ...$this->scheduleRules(),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $hasNoDays = $this->input('schedule.mode') === ScheduleMode::Weekly->value
                    && collect(ConversionSchedule::DAYS)->every(fn (string $day): bool => ! $this->boolean("schedule.weekly.{$day}.enabled"));

                if ($hasNoDays) {
                    $validator->errors()->add('schedule.weekly', 'Turn on at least one day. To stop converting for a while, pause the queue instead.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'schedule.*.date_format' => 'Enter a time like 22:00.',
            'schedule.*.required' => 'Enter a time like 22:00.',
            'chmod_file.regex' => 'Enter a 3- or 4-digit octal mode like 0664.',
            'chown_group.regex' => 'Enter a valid group name or numeric GID (letters, numbers, dots, hyphens, or underscores).',
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function scheduleRules(): array
    {
        $isDaily = $this->input('schedule.mode') === ScheduleMode::Daily->value;
        $isWeekly = $this->input('schedule.mode') === ScheduleMode::Weekly->value;
        $time = fn (bool $isUsed): array => [Rule::excludeIf(! $isUsed), 'required', 'date_format:H:i'];

        return [
            'schedule' => ['sometimes', 'required', 'array'],
            'schedule.mode' => ['required_with:schedule', Rule::enum(ScheduleMode::class)],
            'schedule.daily.start' => $time($isDaily),
            'schedule.daily.end' => $time($isDaily),
            ...collect(ConversionSchedule::DAYS)->flatMap(function (string $day) use ($isWeekly, $time): array {
                $isUsed = $isWeekly && $this->boolean("schedule.weekly.{$day}.enabled");

                return [
                    "schedule.weekly.{$day}.enabled" => [Rule::excludeIf(! $isWeekly), 'required', 'boolean'],
                    "schedule.weekly.{$day}.start" => $time($isUsed),
                    "schedule.weekly.{$day}.end" => $time($isUsed),
                ];
            })->all(),
        ];
    }
}

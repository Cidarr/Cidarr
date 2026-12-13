<?php

use App\Enums\ScheduledTask;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

foreach (ScheduledTask::cases() as $task) {
    $cron = $task->cronExpression();

    if ($cron === null) {
        continue;
    }

    Schedule::command("cidarr:run-task {$task->value} --scheduled")
        ->cron($cron);
}

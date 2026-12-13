<?php

namespace App\Console\Commands;

use App\Actions\RunScheduledTask;
use App\Enums\ScheduledTask;
use Illuminate\Console\Command;

class RunScheduledTaskCommand extends Command
{
    protected $signature = 'cidarr:run-task {task : The scheduled task key} {--scheduled : Mark the run as triggered by the scheduler}';

    protected $description = 'Run a named scheduled task and record its execution history';

    public function handle(RunScheduledTask $runScheduledTask): int
    {
        $task = ScheduledTask::tryFrom((string) $this->argument('task'));

        if ($task === null) {
            $this->error('Unknown scheduled task.');

            return self::FAILURE;
        }

        $trigger = $this->option('scheduled') ? 'scheduled' : 'manual';
        $run = $runScheduledTask->handle($task, $trigger);

        if ($run->message !== null) {
            $this->line($run->message);
        }

        return $run->status === 'completed' ? self::SUCCESS : self::FAILURE;
    }
}

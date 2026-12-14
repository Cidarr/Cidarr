<?php

namespace App\Http\Controllers\System;

use App\Actions\RunScheduledTask;
use App\Enums\ScheduledTask;
use App\Http\Controllers\Controller;
use App\Models\TaskRun;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class TasksController extends Controller
{
    public function index(): Response
    {
        $latestByTask = TaskRun::query()
            ->whereIn('id', TaskRun::query()->selectRaw('MAX(id)')->groupBy('task'))
            ->get()
            ->keyBy(fn (TaskRun $run): string => $run->task->value);

        $scheduled = collect(ScheduledTask::cases())
            ->map(function (ScheduledTask $task) use ($latestByTask): array {
                /** @var TaskRun|null $lastRun */
                $lastRun = $latestByTask->get($task->value);

                return [
                    'key' => $task->value,
                    'name' => $task->label(),
                    'interval' => $task->intervalLabel(),
                    'lastExecution' => $lastRun !== null
                        ? ($lastRun->finished_at ?? $lastRun->started_at)->toIso8601String()
                        : null,
                    'lastDurationMs' => $lastRun?->duration_ms,
                    'lastStatus' => $lastRun?->status,
                    'lastMessage' => $lastRun?->message,
                    'nextExecution' => $task->nextExecution()?->toIso8601String(),
                ];
            })
            ->all();

        $recentRuns = TaskRun::query()
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(fn (TaskRun $run): array => [
                'id' => $run->id,
                'task' => $run->task->value,
                'name' => $run->task->label(),
                'trigger' => $run->trigger,
                'status' => $run->status,
                'startedAt' => $run->started_at->toIso8601String(),
                'finishedAt' => $run->finished_at?->toIso8601String(),
                'durationMs' => $run->duration_ms,
                'message' => $run->message,
            ])
            ->all();

        return Inertia::render('system/Tasks', [
            'scheduled' => $scheduled,
            'recentRuns' => $recentRuns,
        ]);
    }

    public function run(string $task, RunScheduledTask $runScheduledTask): RedirectResponse
    {
        $scheduledTask = ScheduledTask::tryFrom($task);

        abort_if($scheduledTask === null, 404);

        $run = $runScheduledTask->handle($scheduledTask, 'manual');

        Inertia::flash('toast', $run->status === 'completed'
            ? ['type' => 'success', 'message' => __(':task finished.', ['task' => $scheduledTask->label()])]
            : ['type' => 'error', 'message' => __(':task failed: :error', ['task' => $scheduledTask->label(), 'error' => $run->message ?? 'Unknown error'])]);

        return back();
    }
}

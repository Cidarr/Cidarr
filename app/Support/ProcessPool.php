<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Throwable;

final class ProcessPool
{
    private const int POLL_MILLISECONDS = 50;

    private const int POLLS_PER_CHECK = 20;

    /** @var array<int, array{task: Generator<int, array<int, string>, ProcessResult, void>, process: PausableProcess}> */
    private array $running = [];

    private readonly CarbonImmutable $startedAt;

    private ?CarbonImmutable $pausedAt = null;

    private float $pausedSeconds = 0.0;

    public function __construct(
        private readonly int $workers,
        private readonly ?ConversionControl $control = null,
    ) {
        $this->startedAt = CarbonImmutable::now();
    }

    /**
     * @param  iterable<int, Generator<int, array<int, string>, ProcessResult, void>>  $tasks
     * @param  (Closure(Closure(): void): void)|null  $onStart
     * @param  (Closure(int, string): void)|null  $onOutput
     */
    public function run(iterable $tasks, ?Closure $onStart = null, ?Closure $onOutput = null): void
    {
        $waiting = (fn (): Generator => yield from $tasks)();

        if ($onStart !== null) {
            $onStart($this->stop(...));
        }

        try {
            for ($poll = 0; $waiting->valid() || $this->running !== []; $poll++) {
                if ($poll % self::POLLS_PER_CHECK === 0) {
                    $this->pauseOrResume();

                    if ($onOutput !== null) {
                        collect($this->running)->each(fn (array $worker, int $key) => $onOutput($key, $worker['process']->latestOutput()));
                    }
                }

                if ($this->pausedAt === null) {
                    $this->continueFinished();

                    while ($waiting->valid() && count($this->running) < $this->workers) {
                        $key = $waiting->key();
                        $task = $waiting->current();
                        $waiting->next();
                        $this->startNextStep($key, $task);
                    }
                }

                Sleep::for(self::POLL_MILLISECONDS)->milliseconds();
            }
        } catch (Throwable $exception) {
            $this->stop();

            throw $exception;
        } finally {
            $this->markResumed();
        }
    }

    public function stop(): void
    {
        collect($this->running)
            ->each(fn (array $worker) => $worker['process']->terminate())
            ->each(fn (array $worker) => $worker['process']->stop());
    }

    public function activeSeconds(): float
    {
        return $this->startedAt->diffInSeconds(CarbonImmutable::now()) - $this->pausedSeconds - $this->currentPauseSeconds();
    }

    private function continueFinished(): void
    {
        foreach ($this->running as $key => $worker) {
            if ($worker['process']->isRunning()) {
                continue;
            }

            unset($this->running[$key]);
            $worker['task']->send($worker['process']->wait());
            $this->startNextStep($key, $worker['task']);
        }
    }

    /**
     * @param  Generator<int, array<int, string>, ProcessResult, void>  $task
     */
    private function startNextStep(int $key, Generator $task): void
    {
        if (! $task->valid()) {
            return;
        }

        $this->running[$key] = [
            'task' => $task,
            'process' => new PausableProcess(Process::forever()->start($task->current())),
        ];
    }

    private function pauseOrResume(): void
    {
        if ($this->control === null) {
            return;
        }

        $shouldPause = $this->control->shouldPause();

        if ($shouldPause === ($this->pausedAt !== null)) {
            return;
        }

        if ($shouldPause) {
            collect($this->running)->each(fn (array $worker) => $worker['process']->suspend());
            $this->pausedAt = CarbonImmutable::now();
            $this->control->recordPause();

            return;
        }

        collect($this->running)->each(fn (array $worker) => $worker['process']->resume());
        $this->markResumed();
    }

    private function markResumed(): void
    {
        if ($this->pausedAt === null) {
            return;
        }

        $this->pausedSeconds += $this->currentPauseSeconds();
        $this->pausedAt = null;
        $this->control?->recordResume();
    }

    private function currentPauseSeconds(): float
    {
        return $this->pausedAt?->diffInSeconds(CarbonImmutable::now()) ?? 0.0;
    }
}

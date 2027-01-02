<?php

namespace App\Support;

use App\Exceptions\FfmpegFailed;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Exception\LogicException;
use Symfony\Component\Process\Exception\RuntimeException;
use Throwable;

final class PausableProcess
{
    private const int POLL_MILLISECONDS = 100;

    private const int POLLS_PER_CHECK = 10;

    private readonly CarbonImmutable $startedAt;

    private ?CarbonImmutable $pausedAt = null;

    private float $pausedSeconds = 0.0;

    public function __construct(
        private readonly InvokedProcess|FakeInvokedProcess $process,
        private readonly ?ConversionControl $control = null,
    ) {
        $this->startedAt = CarbonImmutable::now();
    }

    /**
     * @param  (Closure(): void)|null  $onCheck
     */
    public function wait(?int $timeoutSeconds = null, ?Closure $onCheck = null): ProcessResult
    {
        try {
            for ($poll = 0; $this->process->running(); $poll++) {
                if ($poll % self::POLLS_PER_CHECK === 0) {
                    $this->pauseOrResume();

                    if ($onCheck !== null) {
                        $onCheck();
                    }
                }

                if ($timeoutSeconds !== null && $this->activeSeconds() > $timeoutSeconds) {
                    throw new FfmpegFailed("ffmpeg did not finish within {$timeoutSeconds} seconds.");
                }

                Sleep::for(self::POLL_MILLISECONDS)->milliseconds();
            }

            return $this->process->wait();
        } catch (Throwable $exception) {
            $this->stop();

            throw $exception;
        } finally {
            $this->markResumed();
        }
    }

    public function id(): int
    {
        return (int) $this->process->id();
    }

    public function terminate(): void
    {
        $this->signal(SIGTERM);
        $this->signal(SIGCONT); // a process stopped with SIGSTOP only handles SIGTERM after it continues
    }

    public function stop(): void
    {
        $this->signal(SIGCONT);
        $this->process->stop(2);
    }

    public function isRunning(): bool
    {
        return $this->process->running();
    }

    public function latestOutput(): string
    {
        return $this->process->latestOutput();
    }

    public function latestErrorOutput(): string
    {
        return $this->process->latestErrorOutput();
    }

    public function suspend(): void
    {
        $this->signal(SIGSTOP);
    }

    public function resume(): void
    {
        $this->signal(SIGCONT);
    }

    public function activeSeconds(): float
    {
        return $this->startedAt->diffInSeconds(CarbonImmutable::now()) - $this->pausedSeconds - $this->currentPauseSeconds();
    }

    private function pauseOrResume(): void
    {
        if ($this->control === null) {
            return;
        }

        $shouldPause = $this->control->shouldPause();

        if ($shouldPause && $this->pausedAt === null) {
            $this->suspend();
            $this->pausedAt = CarbonImmutable::now();
            $this->control->recordPause();
        }

        if (! $shouldPause && $this->pausedAt !== null) {
            $this->resume();
            $this->markResumed();
        }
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

    private function signal(int $signal): void
    {
        if (! $this->process->running()) {
            return;
        }

        try {
            $this->process->signal($signal);
        } catch (LogicException|RuntimeException) { // Symfony throws when the process exits between the check and the signal
            return;
        }
    }
}

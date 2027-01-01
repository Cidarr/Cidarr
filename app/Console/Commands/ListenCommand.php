<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

abstract class ListenCommand extends Command
{
    private const int IDLE_SECONDS = 2;

    private bool $stopping = false;

    private InvokedProcess|FakeInvokedProcess|null $worker = null;

    abstract protected function workerCommand(): string;

    public function handle(): int
    {
        $this->trap([SIGTERM, SIGINT, SIGQUIT], function (): void {
            $this->stopping = true;
            $this->stopWorker();
        });

        while (! $this->stopping) {
            $this->runWorkerOnce();

            if (! $this->stopping) {
                Sleep::for(self::IDLE_SECONDS)->seconds();
            }
        }

        return self::SUCCESS;
    }

    private function runWorkerOnce(): void
    {
        $this->worker = Process::forever()->start(
            [PHP_BINARY, base_path('artisan'), $this->workerCommand(), '--once'],
            fn (string $type, string $output) => $this->output->write($output),
        );

        if ($this->stopping) {
            $this->stopWorker();
        }

        $this->worker->wait();
    }

    private function stopWorker(): void
    {
        if ($this->worker?->running()) {
            $this->worker->signal(SIGTERM);
        }
    }
}

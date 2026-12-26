<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

#[Signature('cidarr:encoder:listen')]
#[Description('For development: run the encoder in a new process for every conversion, so code changes apply without a restart')]
class ListenEncoder extends Command
{
    private const int IDLE_SECONDS = 2;

    private bool $stopping = false;

    private InvokedProcess|FakeInvokedProcess|null $encoder = null;

    public function handle(): int
    {
        $this->trap([SIGTERM, SIGINT, SIGQUIT], function (): void {
            $this->stopping = true;
            $this->stopEncoder();
        });

        while (! $this->stopping) {
            $this->runEncoderOnce();

            if (! $this->stopping) {
                Sleep::for(self::IDLE_SECONDS)->seconds();
            }
        }

        return self::SUCCESS;
    }

    private function runEncoderOnce(): void
    {
        $this->encoder = Process::forever()->start(
            [PHP_BINARY, base_path('artisan'), 'cidarr:encoder', '--once'],
            fn (string $type, string $output) => $this->output->write($output),
        );

        if ($this->stopping) {
            $this->stopEncoder();
        }

        $this->encoder->wait();
    }

    private function stopEncoder(): void
    {
        if ($this->encoder?->running()) {
            $this->encoder->signal(SIGTERM);
        }
    }
}

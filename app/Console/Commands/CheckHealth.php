<?php

namespace App\Console\Commands;

use App\Actions\CheckSystemHealth;
use App\Data\HealthCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cidarr:check-health')]
#[Description('Run the health checks shown on System → Status and cache the Sonarr/Radarr results for the sidebar badge')]
class CheckHealth extends Command
{
    public function handle(CheckSystemHealth $checkSystemHealth): int
    {
        $checks = $checkSystemHealth->handle()->checks;

        if ($checks->isEmpty()) {
            $this->components->info('No issues with your configuration.');

            return self::SUCCESS;
        }

        $checks->each(fn (HealthCheck $check) => $this->components->warn("[{$check->type->value}] {$check->message}"));

        return self::SUCCESS;
    }
}

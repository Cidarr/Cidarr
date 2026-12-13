<?php

namespace App\Console\Commands;

use App\Enums\AuthenticationRequired;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('cidarr:reset-auth {--force : Skip the confirmation prompt}')]
#[Description('Remove the user and the authentication setting so the next visit opens first-run setup again')]
class ResetAuthentication extends Command
{
    public function handle(): int
    {
        if (! $this->option('force') && ! $this->confirm('This removes the user and logs out every session. Continue?')) {
            return self::FAILURE;
        }

        DB::transaction(function (): void {
            User::query()->delete();
            AuthenticationRequired::forget();
            DB::table('sessions')->delete();
        });

        $this->components->info('Authentication reset. Open cidarr in a browser to run first-run setup again.');

        return self::SUCCESS;
    }
}

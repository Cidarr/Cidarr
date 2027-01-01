<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('cidarr:encoder:listen')]
#[Description('For development: run the encoder in a new process for every conversion, so code changes apply without a restart')]
class ListenEncoder extends ListenCommand
{
    protected function workerCommand(): string
    {
        return 'cidarr:encoder';
    }
}

<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('cidarr:uploader:listen')]
#[Description('For development: start the uploader again every time the queue is empty, so code changes apply without a restart')]
class ListenUploader extends ListenCommand
{
    protected function workerCommand(): string
    {
        return 'cidarr:uploader';
    }
}

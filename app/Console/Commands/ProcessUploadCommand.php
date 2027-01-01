<?php

namespace App\Console\Commands;

use App\Actions\ProcessUpload;
use App\Models\Upload;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cidarr:process-upload {upload : The upload ID to process}')]
#[Description('Process a single queued upload')]
class ProcessUploadCommand extends Command
{
    public function handle(ProcessUpload $processUpload): int
    {
        $upload = Upload::query()->find($this->argument('upload'));

        if ($upload === null) {
            return self::SUCCESS;
        }

        $interrupted = false;
        $parentProcess = posix_getppid();

        $this->trap([SIGTERM, SIGINT, SIGQUIT], function () use (&$interrupted): void {
            $interrupted = true;
        });

        $processUpload->handle($upload, static function () use (&$interrupted, $parentProcess): bool {
            return $interrupted || posix_getppid() !== $parentProcess;
        });

        return self::SUCCESS;
    }
}

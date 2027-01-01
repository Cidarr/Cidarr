<?php

namespace App\Console\Commands;

use App\Actions\ProcessConversion;
use App\Models\Conversion;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;

#[Signature('cidarr:process-conversion {conversion : The conversion ID to process}')]
#[Description('Process a single queued conversion')]
class ProcessConversionCommand extends Command
{
    public function handle(ProcessConversion $processConversion): int
    {
        $conversion = Conversion::query()->find($this->argument('conversion'));

        if ($conversion === null) {
            $this->components->error("Conversion #{$this->argument('conversion')} not found.");

            return self::FAILURE;
        }

        Context::add('conversion', $conversion->id);

        $interrupted = false;

        /** @var (Closure(): void)|null $stopFfmpeg */
        $stopFfmpeg = null;

        $this->trap([SIGTERM, SIGINT, SIGQUIT], function () use (&$interrupted, &$stopFfmpeg): void {
            $interrupted = true;

            if ($stopFfmpeg !== null) {
                $stopFfmpeg();
            }
        });

        $processConversion->handle(
            $conversion,
            isInterrupted: static function () use (&$interrupted): bool {
                return $interrupted;
            },
            onStart: static function (?Closure $stop) use (&$interrupted, &$stopFfmpeg): void {
                $stopFfmpeg = $stop;

                if ($interrupted && $stop !== null) {
                    $stop();
                }
            },
        );

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Actions\ConvertMediaFile;
use App\Actions\EncodeInTwoPasses;
use App\Actions\EncodeScenes;
use App\Actions\ReplaceOriginal;
use App\Enums\ContainerFormat;
use App\Enums\ConversionStatus;
use App\Models\Conversion;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

#[Signature('cidarr:recover-conversions')]
#[Description('Before the encoder starts: requeue conversions a crash or restart interrupted')]
class RecoverConversions extends Command
{
    public function handle(): int
    {
        $messages = [];

        DB::transaction(function () use (&$messages): void {
            Conversion::query()
                ->whereIn('status', [ConversionStatus::Sampling, ConversionStatus::Converting, ConversionStatus::Verifying])
                ->get()
                ->each(function (Conversion $conversion) use (&$messages): void {
                    foreach (ContainerFormat::cases() as $container) {
                        $partial = ConvertMediaFile::partialPathFor(ReplaceOriginal::replacementPathFor($conversion->path, $container));
                        File::delete($partial);
                        EncodeInTwoPasses::forget($partial);
                    }

                    File::delete(File::glob(addcslashes(File::dirname($conversion->path), '*?[]\\').'/.cidarr-sample-*'));

                    if ($conversion->cancel_requested) {
                        EncodeScenes::forget($conversion->path);
                        $conversion->finish(ConversionStatus::Cancelled);
                        $messages[] = ['info', "Cancelled {$conversion->fileName()}: cancellation was requested before the encoder stopped."];

                        return;
                    }

                    $phase = match ($conversion->status) {
                        ConversionStatus::Sampling => 'sampled',
                        ConversionStatus::Verifying => 'verified',
                        default => 'converted',
                    };

                    $conversion->update([
                        'status' => ConversionStatus::Queued,
                        'phase_detail' => null,
                        'steps' => null,
                        'command' => null,
                        'duration' => null,
                        'seconds_done' => null,
                        'speed' => null,
                        'cancel_requested' => false,
                        'started_at' => null,
                        'paused_at' => null,
                        'paused_seconds' => 0,
                    ]);
                    $messages[] = ['info', "Requeued {$conversion->fileName()}: the encoder stopped while it was being {$phase}."];
                });

            Conversion::query()
                ->where('status', ConversionStatus::Replacing)
                ->get()
                ->each(function (Conversion $conversion) use (&$messages): void {
                    $conversion->finish(ConversionStatus::Failed, $this->interruptedSwap($conversion));
                    $messages[] = ['warn', "{$conversion->fileName()} needs a manual check: the encoder stopped while it replaced the original."];
                });
        });

        foreach ($messages as [$level, $message]) {
            $level === 'warn' ? $this->components->warn($message) : $this->components->info($message);
        }

        return self::SUCCESS;
    }

    private function interruptedSwap(Conversion $conversion): string
    {
        $replacement = ReplaceOriginal::replacementPathFor($conversion->path);
        $partial = ConvertMediaFile::partialPathFor($replacement);

        return collect([
            'cidarr stopped while it replaced the original, so it did not guess what to keep. Check these files:',
            $this->state('original', $conversion->path),
            $replacement === $conversion->path ? null : $this->state('converted', $replacement),
            $this->state('verified conversion waiting to be moved', $partial),
            'If the recycle bin is on, the original may also be in .cidarr-recycle on the same mount.',
        ])->filter()->join(' ');
    }

    private function state(string $label, string $path): string
    {
        return "{$label} {$path} (".(File::exists($path) ? 'exists' : 'missing').').';
    }
}

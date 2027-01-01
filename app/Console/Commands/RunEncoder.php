<?php

namespace App\Console\Commands;

use App\Actions\ConvertMediaFile;
use App\Actions\ReplaceOriginal;
use App\Data\ConversionSchedule;
use App\Data\EncodingSettings;
use App\Data\QueueSettings;
use App\Enums\ContainerFormat;
use App\Enums\ConversionStatus;
use App\Models\Conversion;
use App\Support\Processor;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

#[Signature('cidarr:encoder {--once : Process the current slot and exit}')]
#[Description('Supervise queued media conversions, one video encode at a time with room for one file that keeps its video next to it')]
class RunEncoder extends Command
{
    public const string HEARTBEAT_CACHE_KEY = 'encoder.heartbeat';

    public const int HEARTBEAT_TTL_SECONDS = 30;

    private const int TIMEOUT_SECONDS = 86400;

    private const int STALLED_SECONDS = 7200;

    private const int ACTIVE_POLL_SECONDS = 1;

    private const int IDLE_POLL_SECONDS = 2;

    private const int HEARTBEAT_INTERVAL_SECONDS = 10;

    private bool $stopping = false;

    private int $lastHeartbeatAt = 0;

    public function handle(): int
    {
        $this->stopping = false;
        $this->lastHeartbeatAt = 0;

        /** @var array<int, array{conversion: Conversion, process: InvokedProcess|FakeInvokedProcess, launchedAt: CarbonInterface}> $running */
        $running = [];

        $this->trap([SIGTERM, SIGINT, SIGQUIT], function (): void {
            $this->stopping = true;
        });

        $this->recordHeartbeat();

        if ($this->option('once')) {
            $this->launchNext($running);

            while ($running !== [] && ! $this->stopping) {
                $this->recordHeartbeat();
                $this->reapFinished($running);

                if ($running !== [] && ! $this->stopping) {
                    $this->launchNext($running);
                    Sleep::for(self::ACTIVE_POLL_SECONDS)->seconds();
                }
            }

            $this->stopAll($running);

            return self::SUCCESS;
        }

        while (! $this->stopping) {
            $this->recordHeartbeat();
            $this->reapFinished($running);
            $this->launchNext($running);

            if (! $this->stopping) {
                Sleep::for($running === [] ? self::IDLE_POLL_SECONDS : self::ACTIVE_POLL_SECONDS)->seconds();
            }
        }

        $this->stopAll($running);

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array{conversion: Conversion, process: InvokedProcess|FakeInvokedProcess, launchedAt: CarbonInterface}>  $running
     */
    private function launchNext(array &$running): void
    {
        $conversion = $this->nextConversion(array_keys($running));

        if ($conversion === null) {
            return;
        }

        $running[$conversion->id] = [
            'conversion' => $conversion,
            'process' => Process::forever()->start([
                ...Processor::backgroundCommand(EncodingSettings::current()->processorThreads),
                PHP_BINARY,
                base_path('artisan'),
                'cidarr:process-conversion',
                (string) $conversion->id,
            ]),
            'launchedAt' => now(),
        ];
    }

    /**
     * @param  array<int, int>  $runningIds
     */
    private function nextConversion(array $runningIds): ?Conversion
    {
        if (QueueSettings::current()->paused) {
            return null;
        }

        $isOutsideHours = ! ConversionSchedule::current()->isOpen();
        $areAllFrozenByHours = $isOutsideHours && Conversion::query()
            ->whereKey($runningIds)
            ->where(fn (Builder $query): Builder => $query->whereNull('paused_at')->orWhere('convert_now', true))
            ->doesntExist();

        $isSlotTaken = $runningIds !== [] && ! $areAllFrozenByHours;

        if ($isSlotTaken && ! $this->areAllEncodingVideo($runningIds)) {
            return null;
        }

        return Conversion::query()
            ->where('status', ConversionStatus::Queued)
            ->when($isOutsideHours, fn (Builder $query): Builder => $query->where('convert_now', true))
            ->when($isSlotTaken, fn (Builder $query): Builder => $query->withoutVideoEncode())
            ->inQueueOrder()
            ->first();
    }

    /**
     * @param  array<int, int>  $runningIds
     */
    private function areAllEncodingVideo(array $runningIds): bool
    {
        return Conversion::query()
            ->findMany($runningIds, ['id', 'steps', 'checks'])
            ->every(fn (Conversion $conversion): bool => $conversion->reencodesVideo());
    }

    /**
     * @param  array<int, array{conversion: Conversion, process: InvokedProcess|FakeInvokedProcess, launchedAt: CarbonInterface}>  $running
     */
    private function reapFinished(array &$running): void
    {
        foreach ($running as $id => $entry) {
            if ($this->hasTimedOut($entry['conversion'], $entry['launchedAt'])) {
                $entry['process']->stop(2);
                $this->handleUnexpectedExit($entry['conversion'], 'The conversion ran for more than 24 hours and stopped making progress.');
                unset($running[$id]);

                continue;
            }

            if ($entry['process']->running()) {
                continue;
            }

            $result = $entry['process']->wait();
            unset($running[$id]);

            if ($result->failed()) {
                $error = Str::limit($this->withoutLogLines($result->errorOutput()), 500)
                    ?: "The conversion process exited with code {$result->exitCode()}.";
                $this->handleUnexpectedExit($entry['conversion'], $error);
            }
        }
    }

    /**
     * @param  array<int, array{conversion: Conversion, process: InvokedProcess|FakeInvokedProcess, launchedAt: CarbonInterface}>  $running
     */
    private function stopAll(array &$running): void
    {
        foreach ($running as $entry) {
            if ($entry['process']->running()) {
                $entry['process']->signal(SIGTERM);
            }
        }

        foreach ($running as $entry) {
            $entry['process']->stop(2);
        }

        $running = [];
    }

    private function hasTimedOut(Conversion $conversion, CarbonInterface $launchedAt): bool
    {
        $elapsedSeconds = $launchedAt->diffInSeconds(now());

        if ($elapsedSeconds <= self::TIMEOUT_SECONDS) {
            return false;
        }

        $fresh = $conversion->fresh();

        return $elapsedSeconds - ($fresh?->totalPausedSeconds() ?? 0.0) > self::TIMEOUT_SECONDS
            && ($fresh?->updated_at?->diffInSeconds(now()) ?? INF) > self::STALLED_SECONDS;
    }

    private function handleUnexpectedExit(Conversion $conversion, string $error): void
    {
        $fresh = $conversion->fresh();

        if ($fresh === null || ! $fresh->status->isActive()) {
            return;
        }

        if ($fresh->status === ConversionStatus::Replacing) {
            $fresh->finish(ConversionStatus::Failed, $error);

            return;
        }

        $fresh->finish(ConversionStatus::Failed, $error);

        foreach (ContainerFormat::cases() as $container) {
            File::delete(ConvertMediaFile::partialPathFor(ReplaceOriginal::replacementPathFor($fresh->path, $container)));
        }
    }

    private function withoutLogLines(string $errorOutput): string
    {
        return Str::of($errorOutput)
            ->replaceMatches('/^\[[^\]]+\] \w+\.(DEBUG|INFO|NOTICE|WARNING): .*\R?/m', '')
            ->trim()
            ->toString();
    }

    private function recordHeartbeat(): void
    {
        $now = now()->getTimestamp();

        if ($now - $this->lastHeartbeatAt < self::HEARTBEAT_INTERVAL_SECONDS) {
            return;
        }

        Cache::put(self::HEARTBEAT_CACHE_KEY, $now, self::HEARTBEAT_TTL_SECONDS);
        $this->lastHeartbeatAt = $now;
    }
}

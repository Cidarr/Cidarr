<?php

namespace App\Http\Controllers\Activity;

use App\Actions\EncodeScenes;
use App\Console\Commands\RunEncoder;
use App\Data\ConversionSchedule;
use App\Data\QueueSettings;
use App\Enums\ConversionStatus;
use App\Enums\ConversionWorkType;
use App\Enums\ScheduleMode;
use App\Http\Controllers\Controller;
use App\Models\ArrConnection;
use App\Models\Conversion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class QueueController extends Controller
{
    public function index(): Response
    {
        $schedule = ConversionSchedule::current();

        return Inertia::render('activity/Queue', [
            'hasArrConnections' => ArrConnection::query()->where('enabled', true)->exists(),
            'encoderRunning' => Cache::has(RunEncoder::HEARTBEAT_CACHE_KEY),
            'queuePaused' => QueueSettings::current()->paused,
            'schedule' => [
                'isSet' => $schedule->mode !== ScheduleMode::Always,
                'isOpen' => $schedule->isOpen(),
                'opensAt' => $schedule->opensAt()?->toIso8601String(),
            ],
            'conversions' => Conversion::query()
                ->with(['arrConnection', 'mediaFile.movie', 'mediaFile.episodes'])
                ->whereIn('status', ConversionStatus::active())
                ->inQueueOrder()
                ->get()
                ->map(function (Conversion $conversion): array {
                    $workType = $this->workType($conversion);
                    $isProgressing = $conversion->status === ConversionStatus::Converting && $conversion->paused_at === null;

                    return [
                        'id' => $conversion->id,
                        'fileName' => $conversion->fileName(),
                        'directory' => File::dirname($conversion->path),
                        'path' => $conversion->path,
                        'mediaUrl' => $this->mediaUrl($conversion),
                        'status' => $conversion->status->value,
                        'statusLabel' => $conversion->status->label(),
                        'phaseDetail' => $conversion->phase_detail,
                        'workType' => $workType?->value,
                        'workTypeLabel' => $workType?->label(),
                        'source' => $conversion->arrConnection !== null
                            ? [
                                'name' => $conversion->arrConnection->name,
                                'type' => $conversion->arrConnection->type->value,
                            ]
                            : null,
                        'percent' => $this->percent($conversion),
                        'duration' => $conversion->duration,
                        'secondsDone' => $conversion->status === ConversionStatus::Converting ? $conversion->seconds_done : null,
                        'speed' => $isProgressing ? $conversion->speed : null,
                        'secondsLeft' => $isProgressing ? $conversion->secondsLeft() : null,
                        'steps' => $conversion->steps ?? [],
                        'checks' => $conversion->checks ?? [],
                        'command' => $conversion->command,
                        'createdAt' => $conversion->created_at?->toIso8601String(),
                        'startedAt' => $conversion->started_at?->toIso8601String(),
                        'pausedAt' => $conversion->paused_at?->toIso8601String(),
                        'pausedSeconds' => $conversion->paused_seconds,
                        'cancelRequested' => $conversion->cancel_requested,
                        'convertNow' => $conversion->convert_now,
                    ];
                }),
        ]);
    }

    public function pause(): RedirectResponse
    {
        (new QueueSettings(paused: true))->save();
        Log::info('Paused the queue.');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Queue paused.')]);

        return back();
    }

    public function resume(): RedirectResponse
    {
        (new QueueSettings(paused: false))->save();
        Log::info('Resumed the queue.');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Queue resumed.')]);

        return back();
    }

    public function clear(): RedirectResponse
    {
        $paths = Conversion::query()->where('status', ConversionStatus::Queued)->pluck('path');
        $removed = Conversion::query()
            ->where('status', ConversionStatus::Queued)
            ->update([
                'status' => ConversionStatus::Cancelled,
                'finished_at' => now(),
            ]);

        if ($removed === 0) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('No files are waiting in the queue.')]);

            return back();
        }

        $paths
            ->diff(Conversion::query()->whereIn('status', ConversionStatus::running())->pluck('path'))
            ->each(fn (string $path) => EncodeScenes::forget($path));

        $files = "{$removed} ".Str::plural('file', $removed);
        Log::info("Cleared the queue: removed {$files}.");
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':files removed from the queue.', ['files' => $files])]);

        return back();
    }

    public function moveToTop(Conversion $conversion): RedirectResponse
    {
        Inertia::flash('toast', $this->putOnTop($conversion)
            ? ['type' => 'success', 'message' => __(':file moved to the top of the queue.', ['file' => $conversion->fileName()])]
            : ['type' => 'info', 'message' => __(':file is no longer waiting in the queue.', ['file' => $conversion->fileName()])]);

        return back();
    }

    public function convertNow(Conversion $conversion): RedirectResponse
    {
        if (ConversionSchedule::current()->mode === ScheduleMode::Always) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('No conversion hours are set, so files are converted at any time.')]);

            return back();
        }

        $isMarked = Conversion::query()
            ->whereKey($conversion->id)
            ->whereIn('status', ConversionStatus::active())
            ->update(['convert_now' => true]);

        if ($isMarked === 0) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __(':file is no longer in the queue.', ['file' => $conversion->fileName()])]);

            return back();
        }

        $this->putOnTop($conversion);
        Log::info("Converting {$conversion->fileName()} without waiting for the conversion hours.");

        $isAnotherConverting = Conversion::query()
            ->whereKeyNot($conversion->id)
            ->whereIn('status', ConversionStatus::running())
            ->whereNull('paused_at')
            ->exists();

        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            QueueSettings::current()->paused => __(':file will be converted as soon as you resume the queue.', ['file' => $conversion->fileName()]),
            $isAnotherConverting => __(':file will be converted after the current file.', ['file' => $conversion->fileName()]),
            default => __('Converting :file now.', ['file' => $conversion->fileName()]),
        }]);

        return back();
    }

    public function cancel(Conversion $conversion): RedirectResponse
    {
        $cancelledQueued = Conversion::query()
            ->whereKey($conversion->id)
            ->where('status', ConversionStatus::Queued->value)
            ->update([
                'status' => ConversionStatus::Cancelled->value,
                'finished_at' => now(),
            ]);

        if ($cancelledQueued > 0) {
            EncodeScenes::forget($conversion->path);

            Inertia::flash('toast', ['type' => 'success', 'message' => __(':file removed from the queue.', ['file' => $conversion->fileName()])]);

            return back();
        }

        $requestedCancel = Conversion::query()
            ->whereKey($conversion->id)
            ->whereIn('status', [ConversionStatus::Sampling->value, ConversionStatus::Converting->value])
            ->update(['cancel_requested' => true]);

        if ($requestedCancel > 0) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Cancelling :file…', ['file' => $conversion->fileName()])]);

            return back();
        }

        $status = $conversion->fresh()?->status;

        Inertia::flash('toast', in_array($status, [ConversionStatus::Verifying, ConversionStatus::Replacing], true)
            ? ['type' => 'warning', 'message' => __(':file is already being verified or replaced and can no longer be cancelled.', ['file' => $conversion->fileName()])]
            : ['type' => 'info', 'message' => __(':file is no longer in the queue.', ['file' => $conversion->fileName()])]);

        return back();
    }

    private function putOnTop(Conversion $conversion): bool
    {
        return DB::transaction(fn (): int => Conversion::query()
            ->whereKey($conversion->id)
            ->where('status', ConversionStatus::Queued)
            ->update(['priority' => Conversion::query()->where('status', ConversionStatus::Queued)->max('priority') + 1])) > 0;
    }

    private function workType(Conversion $conversion): ?ConversionWorkType
    {
        if (! empty($conversion->steps)) {
            return ConversionWorkType::fromConversion($conversion);
        }

        if ($conversion->mediaFile !== null && ! empty($conversion->mediaFile->planned_steps)) {
            return ConversionWorkType::fromMediaFile($conversion->mediaFile);
        }

        return null;
    }

    private function mediaUrl(Conversion $conversion): ?string
    {
        $mediaFile = $conversion->mediaFile;

        if ($mediaFile === null) {
            return null;
        }

        if ($mediaFile->movie !== null) {
            return route('movies.show', $mediaFile->movie, absolute: false);
        }

        $episode = $mediaFile->episodes->first();

        if ($episode !== null) {
            return route('series.episodes.show', [
                'series' => $episode->series_id,
                'episode' => $episode->id,
            ], absolute: false);
        }

        return null;
    }

    private function percent(Conversion $conversion): ?float
    {
        if (in_array($conversion->status, [ConversionStatus::Verifying, ConversionStatus::Replacing], true)) {
            return 100.0;
        }

        if ($conversion->status !== ConversionStatus::Converting || ! $conversion->duration || $conversion->seconds_done === null) {
            return null;
        }

        return min(100.0, round($conversion->seconds_done / $conversion->duration * 100, 1));
    }
}

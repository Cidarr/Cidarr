<?php

namespace App\Support;

use App\Data\CloudScene;
use App\Exceptions\FfmpegFailed;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Fluent;
use Illuminate\Support\Number;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

final class CloudScenes
{
    private const int TRANSFERS = 24;

    private const int UPLOADS = 16;

    private const int CHECK_SECONDS = 2;

    private const int WAIT_MILLISECONDS = 250;

    private const int UNREACHABLE_SECONDS = 300;

    private const int MOST_FAILURES = 10;

    private readonly string $job;

    /** @var array<int, true> */
    private array $added = [];

    /** @var array<int, CloudScene> */
    private array $waiting = [];

    /** @var array<int, CloudScene> */
    private array $encoding = [];

    /** @var array<int, Fluent<string, mixed>> */
    private array $encoded = [];

    /** @var array<int, array{scene: CloudScene, report: Fluent<string, mixed>|null, process: InvokedProcess|FakeInvokedProcess}> */
    private array $transfers = [];

    private int $finished = 0;

    private float $finishedSeconds = 0.0;

    private int $failed = 0;

    private bool $hasStarted = false;

    private CarbonImmutable $checkedAt;

    private CarbonImmutable $answeredAt;

    /**
     * @param  Closure(CloudScene, float, float): string  $pathFor
     */
    public function __construct(
        private readonly CloudEncoder $encoder,
        private readonly string $directory,
        private readonly Closure $pathFor,
        private readonly bool $fallsBack,
    ) {
        $this->job = Str::uuid()->toString();
        $this->checkedAt = $this->answeredAt = CarbonImmutable::now();
    }

    public function add(CloudScene $scene): void
    {
        $number = $scene->scene->number;

        if (! isset($this->added[$number])) {
            $this->added[$number] = true;
            $this->waiting[$number] = $scene;
        }
    }

    public function has(int $number): bool
    {
        return isset($this->added[$number]);
    }

    public function update(bool $isPaused = false): void
    {
        $this->finishTransfers();
        $this->check();

        if (! $isPaused) {
            $this->startTransfers();
        }
    }

    /**
     * @param  Closure(): void  $onUpdate
     */
    public function wait(Closure $onUpdate, ?ConversionControl $control = null): void
    {
        $isPaused = false;

        try {
            while ($this->waiting !== [] || $this->encoding !== [] || $this->encoded !== [] || $this->transfers !== []) {
                $shouldPause = $control?->shouldPause() ?? false;

                if ($shouldPause !== $isPaused) {
                    $isPaused = $shouldPause;
                    $isPaused ? $control->recordPause() : $control?->recordResume();
                }

                $this->update($isPaused);
                $onUpdate();

                Sleep::for(self::WAIT_MILLISECONDS)->milliseconds();
            }
        } finally {
            if ($isPaused) {
                $control?->recordResume();
            }
        }
    }

    public function close(): void
    {
        foreach ($this->transfers as ['process' => $process]) {
            $process->stop(2);
        }

        if (! $this->hasStarted) {
            return;
        }

        try {
            $this->encoder->forget($this->job);
        } catch (Throwable $exception) {
            Log::warning("Cidarr couldn't stop the cloud encoding: {$exception->getMessage()} The Worker stops what is still running within two hours.");
        }
    }

    public function encodingCount(): int
    {
        return count($this->encoding) + count($this->encoded);
    }

    public function finishedCount(): int
    {
        return $this->finished;
    }

    public function finishedSeconds(): float
    {
        return $this->finishedSeconds;
    }

    private function startTransfers(): void
    {
        while ($this->waiting !== [] && count($this->transfers) < self::TRANSFERS && $this->uploadCount() < self::UPLOADS) {
            $number = array_key_first($this->waiting);
            $scene = $this->waiting[$number];
            unset($this->waiting[$number]);
            $this->transfers[$number] = ['scene' => $scene, 'report' => null, 'process' => $this->send($scene)];
        }

        while ($this->encoded !== [] && count($this->transfers) < self::TRANSFERS) {
            $number = array_key_first($this->encoded);
            $report = $this->encoded[$number];
            $scene = $this->encoding[$number];
            unset($this->encoded[$number], $this->encoding[$number]);
            $this->transfers[$number] = ['scene' => $scene, 'report' => $report, 'process' => $this->receive($scene, $report)];
        }
    }

    private function uploadCount(): int
    {
        return collect($this->transfers)->whereNull('report')->count();
    }

    private function send(CloudScene $scene): InvokedProcess|FakeInvokedProcess
    {
        $this->hasStarted = true;
        $path = "{$this->directory}/{$scene->scene->number}.cloud";
        $scene->save($path);

        return $this->start('cidarr:send-cloud-scene', $this->job, $path);
    }

    /**
     * @param  Fluent<string, mixed>  $report
     */
    private function receive(CloudScene $scene, Fluent $report): InvokedProcess|FakeInvokedProcess
    {
        return $this->start(
            'cidarr:receive-cloud-scene',
            $this->job,
            (string) $scene->scene->number,
            (string) $report->integer('parts'),
            (string) $report->integer('size'),
            ($this->pathFor)($scene, $report->float('crf'), $report->float('score')),
        );
    }

    private function start(string ...$arguments): InvokedProcess|FakeInvokedProcess
    {
        return Process::forever()->start([PHP_BINARY, base_path('artisan'), ...$arguments]);
    }

    private function finishTransfers(): void
    {
        foreach ($this->transfers as $number => ['scene' => $scene, 'report' => $report, 'process' => $process]) {
            if ($process->running()) {
                continue;
            }

            unset($this->transfers[$number]);
            $result = $process->wait();

            if ($result->failed()) {
                $this->fail($scene, ($report === null ? 'sending it failed: ' : 'downloading it failed: ').Str::limit(trim($result->errorOutput()), 300));
            } elseif ($report === null) {
                $this->encoding[$number] = $scene;
            } else {
                $this->finish($scene, $report);
            }
        }
    }

    private function check(): void
    {
        $now = CarbonImmutable::now();

        if ($this->encoding === [] || $this->checkedAt->diffInSeconds($now) < self::CHECK_SECONDS) {
            return;
        }

        try {
            $reports = $this->encoder->reports($this->job);
            $this->answeredAt = CarbonImmutable::now();
        } catch (Throwable $exception) {
            if ($this->answeredAt->diffInSeconds(CarbonImmutable::now()) > self::UNREACHABLE_SECONDS) {
                $this->giveUp("The Worker hasn't answered for 5 minutes: {$exception->getMessage()}");
            }

            return;
        } finally {
            $this->checkedAt = CarbonImmutable::now();
        }

        foreach ($reports as $number => $report) {
            $scene = $this->encoding[$number] ?? null;

            if ($scene === null || isset($this->encoded[$number])) {
                continue;
            }

            if ($report->has('error')) {
                unset($this->encoding[$number]);
                $this->fail($scene, $report->string('error')->toString());
            } else {
                $this->encoded[$number] = $report;
            }
        }
    }

    /**
     * @param  Fluent<string, mixed>  $report
     */
    private function finish(CloudScene $scene, Fluent $report): void
    {
        $this->finished++;
        $this->finishedSeconds += $scene->scene->duration;

        Log::debug("Scene {$scene->scene->position()} came back from the cloud: ".collect([
            Number::format($scene->scene->frameCount).' frames at '.Duration::clock($scene->scene->start),
            ...$report->collect('tests')->map(fn (array $test): string => "CRF {$test['crf']} = ".Number::format($test['score'], precision: 1)),
            "chose {$report->float('crf')}",
            Number::fileSize($report->integer('size'), maxPrecision: 1),
            'encoding and scoring '.Number::format($report->float('seconds'), maxPrecision: 1).' s',
        ])->join(', '));
    }

    private function fail(CloudScene $scene, string $problem): void
    {
        $this->failed++;
        $message = "Scene {$scene->scene->position()} failed in the cloud: {$problem}";

        if (! $this->fallsBack) {
            throw new FfmpegFailed($message);
        }

        Log::warning("{$message} It is encoded on this server instead.");

        if ($this->finished === 0 && $this->failed === self::MOST_FAILURES) {
            $this->giveUp('The first '.self::MOST_FAILURES.' scenes all failed in the cloud.');
        }
    }

    private function giveUp(string $problem): void
    {
        if (! $this->fallsBack) {
            throw new FfmpegFailed($problem);
        }

        Log::warning("{$problem} The remaining scenes are encoded on this server instead.");
        $this->waiting = $this->encoding = $this->encoded = [];
    }
}

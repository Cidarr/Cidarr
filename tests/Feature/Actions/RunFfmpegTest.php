<?php

use App\Actions\RunFfmpeg;
use App\Data\ConversionProgress;
use App\Data\ConversionSchedule;
use App\Data\FfmpegCommand;
use App\Data\QueueSettings;
use App\Data\Ratio;
use App\Enums\ConversionStatus;
use App\Exceptions\ConversionCancelled;
use App\Exceptions\FfmpegFailed;
use App\Models\Conversion;
use App\Support\ConversionControl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

function ffmpegCommand(?Ratio $frameRate): FfmpegCommand
{
    return new FfmpegCommand(arguments: collect(['-i', 'in.mkv', 'out.mp4']), steps: collect(), tracks: collect(), output: 'out.mp4', frameRate: $frameRate);
}

/**
 * @return Collection<int, ConversionProgress>
 */
function progressFor(FfmpegCommand $command, string $output): Collection
{
    Process::fake(['*' => Process::result(output: $output)]);
    $updates = collect();

    app(RunFfmpeg::class)->handle($command, function (ConversionProgress $progress) use ($updates): void {
        $updates->push($progress);
    });

    return $updates;
}

test('reports progress from the video frames encoded, since out_time stalls on sparse subtitle tracks', function () {
    $updates = progressFor(ffmpegCommand(new Ratio(25, 1)), "frame=250\nout_time_us=8500000\nprogress=continue\n");

    expect($updates->last()?->seconds)->toBe(10.0);
});

test('uses out_time when it is further along than the frame count', function () {
    $updates = progressFor(ffmpegCommand(new Ratio(24, 1)), "frame=11990\nout_time_us=500000000\nprogress=continue\n");

    expect($updates->last()?->seconds)->toBe(500.0);
});

test('falls back to out_time when the frame rate is unknown', function () {
    $updates = progressFor(ffmpegCommand(null), "frame=0\nout_time_us=N/A\nprogress=continue\nframe=250\nout_time_us=12500000\nprogress=continue\n");

    expect($updates->last()?->seconds)->toBe(12.5);
});

test('fails with the error ffmpeg printed and attaches its output', function () {
    Process::fake(['*' => Process::result(errorOutput: "Unknown encoder 'libx265'\n", exitCode: 1)]);

    try {
        app(RunFfmpeg::class)->handle(ffmpegCommand(null));
        test()->fail('Expected FfmpegFailed to be thrown.');
    } catch (FfmpegFailed $exception) {
        expect($exception->getMessage())->toBe("Unknown encoder 'libx265'")
            ->and($exception->output)->toBe("Unknown encoder 'libx265'");
    }
});

test('leaves the thread warnings x265 prints in Docker out of the error', function () {
    $warnings = Str::repeat("x265 [error]: unable to set thread affinity for NUMA node mask\n", 20);
    Process::fake(['*' => Process::result(errorOutput: "{$warnings}No space left on device\n", exitCode: 1)]);

    expect(fn () => app(RunFfmpeg::class)->handle(ffmpegCommand(null)))->toThrow(FfmpegFailed::class, 'No space left on device');
});

test('captures stderr output on success and truncates large logs to the tail on a line boundary', function () {
    Process::fake(['*' => Process::result(errorOutput: "Non-monotonous DTS in output stream\n")]);

    expect(app(RunFfmpeg::class)->handle(ffmpegCommand(null)))->toBe('Non-monotonous DTS in output stream');

    $line = str_repeat('w', 99)."\n";
    $tail = "final warning line\n";
    Process::fake(['*' => Process::result(errorOutput: str_repeat($line, 800).$tail)]);

    $captured = app(RunFfmpeg::class)->handle(ffmpegCommand(null));

    expect($captured)
        ->toStartWith("... [truncated]\n".$line)
        ->toEndWith('final warning line')
        ->and(strlen((string) $captured))->toBeLessThanOrEqual(RunFfmpeg::MAX_OUTPUT_BYTES + 32);
});

function useSlowFfmpeg(): string
{
    Storage::fake()->put('ffmpeg', <<<'SH'
        #!/bin/sh
        echo $$ > "$(dirname "$0")/pid"
        for second in $(seq 1 20); do
            printf 'out_time_us=%s000000\nprogress=continue\n' "$second"
            sleep 0.05
        done
        SH);
    chmod(Storage::path('ffmpeg'), 0755);
    config()->set('cidarr.ffmpeg', Storage::path('ffmpeg'));

    return Storage::path('pid');
}

function processState(string $pidFile): ?string
{
    $status = '/proc/'.trim(File::get($pidFile)).'/status';

    return File::exists($status) ? Str::match('/^State:\s+(\w)/m', File::get($status)) : null;
}

test('freezes ffmpeg while the queue is paused and continues where it stopped, without counting the pause in the speed', function () {
    $pidFile = useSlowFfmpeg();
    $conversion = Conversion::factory()->converting()->create();
    $updates = collect();
    $stateWhilePaused = null;

    Conversion::updated(function (Conversion $updated) use ($pidFile, &$stateWhilePaused): void {
        if ($updated->wasChanged('paused_at') && $updated->paused_at !== null) {
            usleep(20_000);
            $stateWhilePaused = processState($pidFile);
            $this->travel(8)->hours();
            new QueueSettings(paused: false)->save();
        }
    });

    app(RunFfmpeg::class)->handle(
        ffmpegCommand(null),
        function (ConversionProgress $progress) use ($updates): void {
            if ($updates->isEmpty()) {
                new QueueSettings(paused: true)->save();
            }

            $updates->push($progress);
        },
        control: new ConversionControl($conversion),
    );

    expect($stateWhilePaused)->toBe('T')
        ->and($updates->last()->seconds)->toBe(20.0)
        ->and($updates->last()->speed)->toBeGreaterThan(1.0)
        ->and($conversion->fresh()->paused_at)->toBeNull()
        ->and($conversion->fresh()->paused_seconds)->toBeGreaterThanOrEqual(8 * 3600);
});

test('keeps reporting progress while ffmpeg writes the file again to move the index to the front', function () {
    Storage::fake()->put('ffmpeg', <<<'SH'
        #!/bin/sh
        for output; do :; done
        printf 'out_time_us=100000000\nprogress=continue\n'
        head -c 1000 /dev/zero > "$output"
        exec 3< "$output"
        head -c 250 <&3 > /dev/null
        sleep 1.3
        SH);
    chmod(Storage::path('ffmpeg'), 0755);
    config()->set('cidarr.ffmpeg', Storage::path('ffmpeg'));
    $output = Storage::path('out.mp4');
    $command = new FfmpegCommand(arguments: collect(['-i', 'in.mkv', '-movflags', '+faststart', $output]), steps: collect(), tracks: collect(), output: $output, frameRate: null);
    $events = collect();

    app(RunFfmpeg::class)->handle(
        $command,
        fn (ConversionProgress $progress) => $events->push($progress->seconds),
        onFinishing: fn () => $events->push('finishing'),
    );

    expect($events->unique()->values()->all())->toBe([100.0, 'finishing', 25.0]);
});

test('stops a frozen ffmpeg when its conversion is cancelled while the queue is paused', function () {
    $pidFile = useSlowFfmpeg();
    $conversion = Conversion::factory()->converting()->create();

    Conversion::updated(function (Conversion $updated): void {
        if ($updated->wasChanged('paused_at') && $updated->paused_at !== null) {
            Conversion::query()->whereKey($updated->id)->update(['cancel_requested' => true]);
        }
    });

    expect(fn () => app(RunFfmpeg::class)->handle(
        ffmpegCommand(null),
        fn () => new QueueSettings(paused: true)->save(),
        control: new ConversionControl($conversion),
    ))->toThrow(ConversionCancelled::class);

    expect(processState($pidFile))->toBeNull()
        ->and($conversion->fresh()->paused_at)->toBeNull();
});

test('continues a frozen file when the hours start, but lets the file that goes first finish', function (array $other, bool $waits) {
    ConversionSchedule::fromArray(['mode' => 'daily', 'daily' => ['start' => '22:00', 'end' => '06:00']])->save();
    $this->travelTo('2027-01-11 21:59 UTC');
    $conversion = Conversion::factory()->converting()->create(['steps' => ['Encode video #0 to H.264 1920×1080.']]);
    $otherConversion = Conversion::factory()->converting()->create(['steps' => ['Encode video #0 to H.264 1920×1080.'], ...$other]);
    $wasPausedAfterOpening = null;
    $polls = 0;

    Process::fake(['*' => Process::describe()->iterations(100)]);
    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($conversion, $otherConversion, &$wasPausedAfterOpening, &$polls): void {
        $polls++;

        if ($polls === 5) {
            $this->travelTo('2027-01-11 22:00 UTC');
        }

        if ($polls === 25) {
            $wasPausedAfterOpening = $conversion->fresh()->paused_at !== null;
            $otherConversion->finish(ConversionStatus::Done);
        }

        if ($polls === 45) {
            expect($conversion->fresh()->paused_at)->toBeNull();
        }
    });

    app(RunFfmpeg::class)->handle(ffmpegCommand(null), control: new ConversionControl($conversion));

    expect($wasPausedAfterOpening)->toBe($waits)
        ->and($polls)->toBeGreaterThan(45);
})->with([
    'another file is converting' => [['paused_at' => null], true],
    'another file is being verified' => [['status' => ConversionStatus::Verifying], true],
    'a frozen file marked to convert now' => [['paused_at' => '2027-01-11 21:00:00', 'convert_now' => true], true],
    'a frozen file that was added later' => [['paused_at' => '2027-01-11 21:00:00'], false],
    'a file that keeps its video' => [['paused_at' => null, 'steps' => ['Copy video #0.']], false],
    'a file still in the queue' => [['status' => ConversionStatus::Queued], false],
]);

test('keeps converting a file marked to convert now outside the hours, until the queue is paused', function () {
    ConversionSchedule::fromArray(['mode' => 'daily', 'daily' => ['start' => '22:00', 'end' => '06:00']])->save();
    $this->travelTo('2027-01-11 12:00 UTC');
    $conversion = Conversion::factory()->converting()->create(['convert_now' => true]);
    $pausedAtPoll = [];
    $polls = 0;

    Process::fake(['*' => Process::describe()->iterations(60)]);
    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($conversion, &$pausedAtPoll, &$polls): void {
        $polls++;
        $pausedAtPoll[$polls] = $conversion->fresh()->paused_at !== null;

        if ($polls === 15) {
            new QueueSettings(paused: true)->save();
        }
    });

    app(RunFfmpeg::class)->handle(ffmpegCommand(null), control: new ConversionControl($conversion));

    expect($pausedAtPoll[15])->toBeFalse()
        ->and($pausedAtPoll[30])->toBeTrue();
});

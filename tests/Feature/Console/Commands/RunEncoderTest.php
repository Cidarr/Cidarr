<?php

use App\Data\ConversionSchedule;
use App\Data\EncodingSettings;
use App\Data\QueueSettings;
use App\Enums\ConversionStatus;
use App\Models\Conversion;
use App\Models\MediaFile;
use App\Support\Processor;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Storage::fake();
});

test('processes the oldest queued conversion, one at a time', function () {
    $first = Conversion::factory()->create();
    $second = Conversion::factory()->create();
    Conversion::factory()->create(['status' => ConversionStatus::Done]);

    Process::fake([
        '*' => function (PendingProcess $process) {
            Conversion::query()
                ->whereKey((int) collect($process->command)->last())
                ->update(['status' => ConversionStatus::Done]);

            return Process::result();
        },
    ]);

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    expect($first->fresh()?->status)->toBe(ConversionStatus::Done)
        ->and($second->fresh()?->status)->toBe(ConversionStatus::Queued);
});

test('marks the conversion failed and removes the partial file if the child process crashes while converting', function () {
    Storage::put('.movie.mp4.partial', 'half');
    $conversion = Conversion::factory()->create(['path' => Storage::path('movie.mkv')]);

    Process::fake([
        '*' => function () use ($conversion) {
            $conversion->update(['status' => ConversionStatus::Converting]);

            return Process::result(errorOutput: 'Allowed memory size exhausted', exitCode: 1);
        },
    ]);

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Failed)
        ->and($conversion->fresh()?->error)->toContain('Allowed memory size exhausted');
    Storage::assertMissing('.movie.mp4.partial');
});

test('shows the real error of a crashed conversion instead of its log lines', function () {
    $conversion = Conversion::factory()->create();

    Process::fake([
        '*' => function () use ($conversion) {
            $conversion->update(['status' => ConversionStatus::Converting]);

            return Process::result(errorOutput: "[2027-01-01 12:00:00] production.DEBUG: Running ffmpeg {\"conversion\":1}\n[2027-01-01 12:00:01] production.INFO: Encoding 2 scenes at once.\nAllowed memory size exhausted\n", exitCode: 255);
        },
    ]);

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    expect($conversion->fresh()?->error)->toBe('Allowed memory size exhausted');
});

test('keeps the partial file if the child process crashes while replacing', function () {
    Storage::put('.movie.mp4.partial', 'verified');
    $conversion = Conversion::factory()->create(['path' => Storage::path('movie.mkv')]);

    Process::fake([
        '*' => function () use ($conversion) {
            $conversion->update(['status' => ConversionStatus::Replacing]);

            return Process::result(errorOutput: 'Killed', exitCode: 137);
        },
    ]);

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Failed)
        ->and($conversion->fresh()?->error)->toContain('Killed');
    Storage::assertExists('.movie.mp4.partial');
});

test('does not overwrite a conversion that already finished if the child exits non-zero', function () {
    Storage::put('.movie.mp4.partial', 'leftover');
    $conversion = Conversion::factory()->create(['path' => Storage::path('movie.mkv')]);

    Process::fake([
        '*' => function () use ($conversion) {
            $conversion->finish(ConversionStatus::Done);

            return Process::result(errorOutput: 'Shutdown warning', exitCode: 1);
        },
    ]);

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Done);
    Storage::assertExists('.movie.mp4.partial');
});

test('does not start queued conversions while the queue is paused', function () {
    $conversion = Conversion::factory()->create();
    new QueueSettings(paused: true)->save();
    Process::fake();

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    Process::assertNothingRan();
    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Queued);
});

test('times out a conversion after 24 hours of converting, not counting the time it was paused, unless it still makes progress', function (int $pausedHours, bool $makesProgress, ConversionStatus $expected) {
    $this->freezeSecond();
    $conversion = Conversion::factory()->create();
    $exitsAfterPolls = 3;

    Process::fake([
        '*' => function () use ($conversion, $exitsAfterPolls) {
            $conversion->update(['status' => ConversionStatus::Converting, 'started_at' => now()]);

            return Process::describe()->iterations($exitsAfterPolls);
        },
    ]);

    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($conversion, $pausedHours, $makesProgress): void {
        $this->travel(15)->hours();
        $conversion->update(['paused_seconds' => $pausedHours * 3600]);

        if ($makesProgress) {
            $conversion->update(['phase_detail' => 'Encoding at '.now()->toTimeString()]);
        }
    });

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    expect($conversion->fresh()?->status)->toBe($expected);
})->with([
    'never paused' => [0, false, ConversionStatus::Failed],
    'paused most of the time' => [40, false, ConversionStatus::Converting],
    'still encoding scenes' => [0, true, ConversionStatus::Converting],
]);

test('only starts queued conversions during the conversion hours', function (string $now, int $expectedProcesses) {
    config()->set('app.schedule_timezone', 'Europe/Amsterdam');
    ConversionSchedule::fromArray(['mode' => 'daily', 'daily' => ['start' => '22:00', 'end' => '06:00']])->save();
    Conversion::factory()->create();
    Process::fake();
    $this->travelTo($now);

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    Process::assertRanTimes(fn (): bool => true, $expectedProcesses);
})->with([
    'before opening' => ['2027-01-11 20:59 UTC', 0],
    'after opening' => ['2027-01-11 21:00 UTC', 1],
]);

test('starts the file at the top of the queue', function () {
    Conversion::factory()->create();
    $import = Conversion::factory()->create(['is_import' => true]);
    Process::fake();

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    Process::assertRanTimes(fn (PendingProcess $process): bool => (int) collect($process->command)->last() === $import->id, 1);
});

test('outside the conversion hours only starts a file marked to convert now, unless the queue is paused', function (bool $paused, int $expectedProcesses) {
    ConversionSchedule::fromArray(['mode' => 'daily', 'daily' => ['start' => '22:00', 'end' => '06:00']])->save();
    new QueueSettings(paused: $paused)->save();
    $this->travelTo('2027-01-11 12:00 UTC');
    Conversion::factory()->create(['priority' => 5]);
    $convertNow = Conversion::factory()->create(['convert_now' => true]);
    Process::fake();

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    Process::assertRanTimes(fn (PendingProcess $process): bool => (int) collect($process->command)->last() === $convertNow->id, $expectedProcesses);
    Process::assertRanTimes(fn (): bool => true, $expectedProcesses);
})->with([
    'queue running' => [false, 1],
    'queue paused' => [true, 0],
]);

test('starts a file marked to convert now beside a file that is frozen by the hours, but never beside one that is converting', function (array $running, int $expectedProcesses) {
    ConversionSchedule::fromArray(['mode' => 'daily', 'daily' => ['start' => '22:00', 'end' => '06:00']])->save();
    $this->travelTo('2027-01-11 22:00 UTC');
    $first = Conversion::factory()->create();

    Process::fake([
        '*' => function (PendingProcess $process) use ($first, $running) {
            $id = (int) collect($process->command)->last();
            Conversion::query()->whereKey($id)->update(['status' => ConversionStatus::Converting]);

            if ($id === $first->id) {
                $first->update($running);

                return Process::describe()->iterations(6);
            }

            return Process::result();
        },
    ]);

    Sleep::fake();
    Sleep::whenFakingSleep(function (): void {
        if (Conversion::query()->count() === 1) {
            $this->travelTo('2027-01-12 06:00 UTC');
            Conversion::factory()->create(['convert_now' => true]);
        }
    });

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    Process::assertRanTimes(fn (): bool => true, $expectedProcesses);
})->with([
    'frozen' => [['paused_at' => '2027-01-12 06:00:00'], 2],
    'still converting' => [['paused_at' => null], 1],
    'frozen, but about to continue itself' => [['paused_at' => '2027-01-12 06:00:00', 'convert_now' => true], 1],
]);

test('runs one file that keeps its video next to an encode, and never next to another such file', function (string $firstStep, int $expectedQuickFiles) {
    $encode = ['Encode video #0 to H.264 1920×1080.'];
    $quick = ['Copy video #0.', 'Convert audio #1 to AAC.'];
    $queue = fn (array $steps, array $attributes = []): Conversion => Conversion::factory()
        ->for(MediaFile::factory()->needsWork()->state(['planned_steps' => $steps]))
        ->create($attributes);

    $first = $queue([$firstStep]);
    $queue($encode);
    $queue($quick, ['force_reencode' => true]);
    Conversion::factory()->create();
    $quickFiles = collect([$queue($quick), $queue($quick)])->map->id;
    $started = collect();

    Process::fake([
        '*' => function (PendingProcess $process) use ($first, $firstStep, $quick, $started) {
            $id = (int) collect($process->command)->last();
            $started->push($id);
            Conversion::query()->findOrFail($id)->update([
                'status' => ConversionStatus::Converting,
                'steps' => $id === $first->id ? [$firstStep] : $quick,
            ]);

            return Process::describe()->iterations(6);
        },
    ]);
    Sleep::fake();

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    expect($started->all())->toBe([$first->id, ...$quickFiles->take($expectedQuickFiles)]);
})->with([
    'next to an encode' => ['Encode video #0 to H.264 1920×1080.', 1],
    'next to a file that keeps its video' => ['Copy video #0.', 0],
]);

test('keeps a conversion on the number of threads that is set', function (?int $threads, int $expected) {
    new EncodingSettings(processorThreads: $threads)->save();
    Conversion::factory()->create();
    $command = [];
    Process::fake(['*' => function (PendingProcess $process) use (&$command) {
        $command = collect($process->command)->takeUntil(PHP_BINARY)->all();

        return Process::result();
    }]);

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    Process::swap(new Factory);
    expect((int) Process::run([...$command, 'nproc'])->throw()->output())->toBe($expected);
})->with([
    'limited' => [1, 1],
    'all threads' => [null, fn () => Processor::threads()],
]);

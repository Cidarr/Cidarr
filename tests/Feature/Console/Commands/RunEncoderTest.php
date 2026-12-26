<?php

use App\Data\ConversionSchedule;
use App\Data\QueueSettings;
use App\Enums\ConversionStatus;
use App\Models\Conversion;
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

test('times out a conversion after 24 hours of converting, not counting the time it was paused', function (int $pausedHours, ConversionStatus $expected) {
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
    Sleep::whenFakingSleep(function () use ($conversion, $pausedHours): void {
        $this->travel(15)->hours();
        $conversion->update(['paused_seconds' => $pausedHours * 3600]);
    });

    $this->artisan('cidarr:encoder', ['--once' => true])->assertSuccessful();

    expect($conversion->fresh()?->status)->toBe($expected);
})->with([
    'never paused' => [0, ConversionStatus::Failed],
    'paused most of the time' => [40, ConversionStatus::Converting],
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

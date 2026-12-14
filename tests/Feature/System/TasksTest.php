<?php

use App\Actions\PruneSystemEvents;
use App\Enums\MediaFileStatus;
use App\Enums\ScheduledTask;
use App\Jobs\AnalyseLibraryFileJob;
use App\Models\MediaFile;
use App\Models\SystemEvent;
use App\Models\TaskRun;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('runs a scheduled task manually and lists the recorded run', function () {
    SystemEvent::factory()->create(['created_at' => now()->subDays(45)]);

    $this->from(route('system.tasks'))
        ->post(route('system.tasks.run', ScheduledTask::PruneEvents->value))
        ->assertRedirect(route('system.tasks'))
        ->assertInertiaFlash('toast.type', 'success');

    expect(SystemEvent::query()->count())->toBe(0);

    $this->get(route('system.tasks'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('recentRuns', 1)
            ->where('recentRuns.0.task', ScheduledTask::PruneEvents->value)
            ->where('recentRuns.0.trigger', 'manual')
            ->where('recentRuns.0.status', 'completed'),
        );
});

test('run-task artisan command records scheduled runs and rejects unknown tasks', function () {
    $this->artisan('cidarr:run-task prune_events --scheduled')
        ->assertSuccessful();

    $run = TaskRun::query()->sole();

    expect($run->task)->toBe(ScheduledTask::PruneEvents)
        ->and($run->trigger)->toBe('scheduled')
        ->and($run->status)->toBe('completed');

    $this->artisan('cidarr:run-task nope')
        ->assertFailed();
});

test('housekeeping prunes old task runs', function () {
    TaskRun::factory()->create(['started_at' => now()->subDays(45)]);
    $recent = TaskRun::factory()->create(['started_at' => now()->subDay()]);

    app(PruneSystemEvents::class)->handle(maxDays: 30);

    expect(TaskRun::query()->pluck('id')->all())->toBe([$recent->id]);
});

test('re-analyse library task marks every file pending and queues forced analysis', function () {
    Queue::fake();

    $first = MediaFile::factory()->directPlay()->create();
    $second = MediaFile::factory()->needsWork()->create(['error' => 'Old error']);

    $this->from(route('system.tasks'))
        ->post(route('system.tasks.run', ScheduledTask::ReanalyseLibrary->value))
        ->assertRedirect(route('system.tasks'))
        ->assertInertiaFlash('toast.type', 'success');

    expect($first->fresh()?->status)->toBe(MediaFileStatus::Pending)
        ->and($second->fresh()?->status)->toBe(MediaFileStatus::Pending)
        ->and($second->fresh()?->error)->toBeNull();

    Queue::assertPushed(AnalyseLibraryFileJob::class, 2);
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $first->id && $job->force === true);
    Queue::assertPushed(AnalyseLibraryFileJob::class, fn (AnalyseLibraryFileJob $job): bool => $job->mediaFileId === $second->id && $job->force === true);

    $this->get(route('system.tasks'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('scheduled.1.key', ScheduledTask::ReanalyseLibrary->value)
            ->where('scheduled.1.interval', 'Manual')
            ->where('scheduled.1.nextExecution', null),
        );
});

test('exposes lastStatus and lastMessage on scheduled tasks when the latest run failed', function () {
    TaskRun::factory()->create([
        'task' => ScheduledTask::CheckHealth,
        'status' => 'failed',
        'message' => 'Connection timed out',
    ]);

    $this->get(route('system.tasks'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('scheduled', fn ($tasks): bool => collect($tasks)->contains(
                fn (array $task): bool => $task['key'] === ScheduledTask::CheckHealth->value
                    && $task['lastStatus'] === 'failed'
                    && $task['lastMessage'] === 'Connection timed out',
            )),
        );
});

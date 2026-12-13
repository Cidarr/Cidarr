<?php

use App\Actions\PruneSystemEvents;
use App\Enums\ScheduledTask;
use App\Models\SystemEvent;
use App\Models\TaskRun;
use App\Models\User;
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

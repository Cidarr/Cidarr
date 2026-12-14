<?php

use App\Actions\PruneSystemEvents;
use App\Models\SystemEvent;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('records info, warning, and error logs in system events while skipping debug logs', function () {
    Log::debug('Ignored debug noise');
    Log::info('Conversion finished', ['component' => 'ProcessConversion', 'file' => 'Movie.mp4']);
    Log::warning('Low disk space', ['component' => 'CheckFreeDiskSpace']);
    Log::error('Boom', ['exception' => new RuntimeException('Something broke')]);

    $this->get(route('system.events', ['level' => 'bogus']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('levelFilter', null)
            ->has('events.data', 3)
            ->where('events.data.0.level', 'error')
            ->where('events.data.0.exception', fn (string $trace): bool => str_contains($trace, 'RuntimeException: Something broke'))
            ->where('events.data.1.level', 'warning')
            ->where('events.data.1.component', 'CheckFreeDiskSpace')
            ->where('events.data.2.level', 'info')
            ->where('events.data.2.component', 'ProcessConversion')
            ->where('events.data.2.message', 'Conversion finished')
            ->where('events.data.2.context', ['file' => 'Movie.mp4']),
        );
});

test('prunes old events by age and row limit', function () {
    $expired = SystemEvent::factory()->create(['created_at' => now()->subDays(45)]);
    $recent = SystemEvent::factory()->count(4)->create(['created_at' => now()->subDay()]);

    $deleted = app(PruneSystemEvents::class)->handle(maxDays: 30, maxRows: 2);

    expect($deleted)->toBe(3)
        ->and(SystemEvent::query()->pluck('id')->all())->toEqualCanonicalizing([
            $recent[2]->id,
            $recent[3]->id,
        ])
        ->and(SystemEvent::query()->whereKey($expired->id)->exists())->toBeFalse();
});

test('respects perPage query parameter and clamps out-of-range values', function () {
    SystemEvent::factory()->count(12)->create();

    $this->get(route('system.events', ['perPage' => 10]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 10)
            ->has('events.data', 10),
        );

    $this->get(route('system.events', ['perPage' => 1]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 5)
            ->has('events.data', 5),
        );

    $this->get(route('system.events', ['perPage' => 999]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 250)
            ->has('events.data', 12),
        );

    $this->get(route('system.events', ['perPage' => 'bogus']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 50)
            ->has('events.data', 12),
        );
});

test('passes unfiltered totalEvents even when filtering to a level with no matches', function () {
    SystemEvent::factory()->count(3)->create(['level' => 'info']);

    $this->get(route('system.events', ['level' => 'error']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('levelFilter', 'error')
            ->where('totalEvents', 3)
            ->where('events.total', 0)
            ->has('events.data', 0),
        );
});

test('reads events page size from cookie when perPage query param is omitted', function () {
    SystemEvent::factory()->count(12)->create();

    $this->withUnencryptedCookie('cidarr_page_size_events', '8')
        ->get(route('system.events'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 8)
            ->has('events.data', 8),
        );

    $this->withUnencryptedCookie('cidarr_page_size_events', '8')
        ->get(route('system.events', ['perPage' => 6]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 6)
            ->has('events.data', 6),
        );
});

test('clamps out-of-range events page to last valid page when records exist', function () {
    SystemEvent::factory()->count(9)->create();

    $this->get(route('system.events', ['perPage' => 5, 'page' => 7]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('events.currentPage', 2)
            ->where('events.lastPage', 2)
            ->where('events.total', 9)
            ->has('events.data', 4),
        );
});

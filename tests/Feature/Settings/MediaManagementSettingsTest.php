<?php

use App\Data\ConversionSchedule;
use App\Data\MediaManagementSettings;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('validates octal chmod file mode and POSIX group name format', function () {
    $user = User::factory()->create();
    $base = [
        'require_approval' => false,
        'recycle_bin' => false,
        'recycle_bin_cleanup_days' => 7,
        'skip_free_space_check' => false,
        'minimum_free_space_mb' => 100,
        'preserve_file_date' => false,
        'set_permissions' => true,
    ];

    $this->actingAs($user)
        ->put(route('settings.media-management.update'), [
            ...$base,
            'chmod_file' => '0660',
            'chown_group' => 'media',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->put(route('settings.media-management.update'), [
            ...$base,
            'chmod_file' => '999',
            'chown_group' => 'bad group!',
        ])
        ->assertSessionHasErrors([
            'chmod_file' => 'Enter a 3- or 4-digit octal mode like 0664.',
            'chown_group',
        ]);
});

test('skips validation and preserves saved values for disabled conditional fields', function () {
    $user = User::factory()->create();

    new MediaManagementSettings(
        recycleBin: true,
        recycleBinCleanupDays: 14,
        skipFreeSpaceCheck: false,
        minimumFreeSpaceMb: 250,
        preserveFileDate: false,
        setPermissions: true,
        chmodFile: '0660',
        chownGroup: 'media',
    )->save();

    $this->actingAs($user)
        ->put(route('settings.media-management.update'), [
            'require_approval' => false,
            'recycle_bin' => false,
            'recycle_bin_cleanup_days' => '',
            'skip_free_space_check' => true,
            'minimum_free_space_mb' => '',
            'preserve_file_date' => true,
            'set_permissions' => false,
            'chmod_file' => 'invalid',
            'chown_group' => 'bad group!',
        ])
        ->assertSessionHasNoErrors();

    $saved = MediaManagementSettings::current();
    expect($saved->recycleBin)->toBeFalse()
        ->and($saved->recycleBinCleanupDays)->toBe(14)
        ->and($saved->skipFreeSpaceCheck)->toBeTrue()
        ->and($saved->minimumFreeSpaceMb)->toBe(250)
        ->and($saved->preserveFileDate)->toBeTrue()
        ->and($saved->setPermissions)->toBeFalse()
        ->and($saved->chmodFile)->toBe('0660')
        ->and($saved->chownGroup)->toBe('media');
});

test('saves require approval mode for new imports', function () {
    $user = User::factory()->create();

    expect(MediaManagementSettings::current()->requireApproval)->toBeFalse();

    $this->actingAs($user)
        ->put(route('settings.media-management.update'), [
            'require_approval' => true,
            'recycle_bin' => false,
            'recycle_bin_cleanup_days' => 7,
            'skip_free_space_check' => false,
            'minimum_free_space_mb' => 100,
        ])
        ->assertSessionHasNoErrors();

    expect(MediaManagementSettings::current()->requireApproval)->toBeTrue();
});

/**
 * @param  array<string, mixed>  $schedule
 * @return array<string, mixed>
 */
function mediaManagementPayload(array $schedule): array
{
    return ['recycle_bin' => false, 'skip_free_space_check' => true, 'schedule' => $schedule];
}

/**
 * @param  array<string, array<string, mixed>>  $days
 * @return array<string, array<string, mixed>>
 */
function weekWith(array $days): array
{
    return [...collect(ConversionSchedule::DAYS)->mapWithKeys(fn (string $day): array => [$day => ['enabled' => false, 'start' => '', 'end' => '']])->all(), ...$days];
}

test('saves conversion hours per weekday and keeps the daily hours for later', function () {
    $this->actingAs(User::factory()->create());

    $this->put(route('settings.media-management.update'), mediaManagementPayload([
        'mode' => 'daily',
        'daily' => ['start' => '23:00', 'end' => '07:30'],
    ]))->assertSessionHasNoErrors();

    $this->put(route('settings.media-management.update'), mediaManagementPayload([
        'mode' => 'weekly',
        'weekly' => weekWith(['monday' => ['enabled' => true, 'start' => '22:00', 'end' => '06:00']]),
    ]))->assertSessionHasNoErrors();

    $this->get(route('settings.media-management.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('schedule.mode', 'weekly')
            ->where('schedule.daily', ['start' => '23:00', 'end' => '07:30'])
            ->where('schedule.weekly.monday', ['enabled' => true, 'start' => '22:00', 'end' => '06:00'])
            ->where('schedule.weekly.tuesday.enabled', false)
            ->where('schedule.weekly.sunday.enabled', false),
        );
});

test('rejects conversion hours that would never convert anything or are not a time', function (array $schedule, string $error) {
    $this->actingAs(User::factory()->create())
        ->put(route('settings.media-management.update'), mediaManagementPayload($schedule))
        ->assertSessionHasErrors($error);

    expect(ConversionSchedule::current()->isOpen())->toBeTrue();
})->with([
    'every day off' => [['mode' => 'weekly', 'weekly' => weekWith([])], 'schedule.weekly'],
    'not a time' => [['mode' => 'daily', 'daily' => ['start' => '25:00', 'end' => '06:00']], 'schedule.daily.start'],
    'missing end' => [['mode' => 'weekly', 'weekly' => weekWith(['friday' => ['enabled' => true, 'start' => '22:00', 'end' => '']])], 'schedule.weekly.friday.end'],
    'unknown mode' => [['mode' => 'sometimes'], 'schedule.mode'],
]);

test('saves the queue order, and keeps it when a request leaves it out', function () {
    $this->actingAs(User::factory()->create());
    $payload = ['recycle_bin' => false, 'skip_free_space_check' => true];

    $this->get(route('settings.media-management.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('queueOrder', 'new_imports_first'));

    $this->put(route('settings.media-management.update'), [...$payload, 'queue_order' => 'oldest_first'])->assertSessionHasNoErrors();
    $this->put(route('settings.media-management.update'), $payload)->assertSessionHasNoErrors();
    $this->put(route('settings.media-management.update'), [...$payload, 'queue_order' => 'random'])->assertSessionHasErrors('queue_order');

    $this->get(route('settings.media-management.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('queueOrder', 'oldest_first'));
});

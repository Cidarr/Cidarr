<?php

use App\Data\MediaManagementSettings;
use App\Models\User;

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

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
        ->assertSessionHasErrors(['chmod_file', 'chown_group']);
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

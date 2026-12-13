<?php

namespace App\Http\Controllers\Settings;

use App\Data\MediaManagementSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\MediaManagementSettingsUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class MediaManagementController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/MediaManagement', MediaManagementSettings::current()->toArray());
    }

    public function update(MediaManagementSettingsUpdateRequest $request): RedirectResponse
    {
        $current = MediaManagementSettings::current();

        new MediaManagementSettings(
            recycleBin: $request->boolean('recycle_bin'),
            recycleBinCleanupDays: $request->integer('recycle_bin_cleanup_days'),
            skipFreeSpaceCheck: $request->boolean('skip_free_space_check'),
            minimumFreeSpaceMb: $request->integer('minimum_free_space_mb'),
            preserveFileDate: $request->has('preserve_file_date')
                ? $request->boolean('preserve_file_date')
                : $current->preserveFileDate,
            setPermissions: $request->has('set_permissions')
                ? $request->boolean('set_permissions')
                : $current->setPermissions,
            chmodFile: $request->has('chmod_file')
                ? $request->string('chmod_file')->toString()
                : $current->chmodFile,
            chownGroup: $request->has('chown_group')
                ? ($request->filled('chown_group') ? $request->string('chown_group')->toString() : null)
                : $current->chownGroup,
            requireApproval: $request->has('require_approval')
                ? $request->boolean('require_approval')
                : $current->requireApproval,
        )->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return back();
    }
}

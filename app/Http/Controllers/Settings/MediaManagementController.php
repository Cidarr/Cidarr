<?php

namespace App\Http\Controllers\Settings;

use App\Data\ConversionSchedule;
use App\Data\MediaManagementSettings;
use App\Enums\QueueOrder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\MediaManagementSettingsUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class MediaManagementController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/MediaManagement', [
            ...MediaManagementSettings::current()->toArray(),
            'queueOrder' => QueueOrder::current()->value,
            'schedule' => ConversionSchedule::current()->toArray(),
            'timezone' => ConversionSchedule::timezone(),
            'serverTime' => now(ConversionSchedule::timezone())->format('H:i'),
        ]);
    }

    public function update(MediaManagementSettingsUpdateRequest $request): RedirectResponse
    {
        $current = MediaManagementSettings::current();

        $recycleBin = $request->boolean('recycle_bin');
        $skipFreeSpaceCheck = $request->boolean('skip_free_space_check');
        $setPermissions = $request->has('set_permissions')
            ? $request->boolean('set_permissions')
            : $current->setPermissions;

        new MediaManagementSettings(
            recycleBin: $recycleBin,
            recycleBinCleanupDays: $recycleBin
                ? $request->integer('recycle_bin_cleanup_days')
                : $current->recycleBinCleanupDays,
            skipFreeSpaceCheck: $skipFreeSpaceCheck,
            minimumFreeSpaceMb: $skipFreeSpaceCheck
                ? $current->minimumFreeSpaceMb
                : $request->integer('minimum_free_space_mb'),
            preserveFileDate: $request->has('preserve_file_date')
                ? $request->boolean('preserve_file_date')
                : $current->preserveFileDate,
            setPermissions: $setPermissions,
            chmodFile: $setPermissions && $request->has('chmod_file')
                ? $request->string('chmod_file')->toString()
                : $current->chmodFile,
            chownGroup: $setPermissions && $request->has('chown_group')
                ? ($request->filled('chown_group') ? $request->string('chown_group')->toString() : null)
                : $current->chownGroup,
            requireApproval: $request->has('require_approval')
                ? $request->boolean('require_approval')
                : $current->requireApproval,
            allowForceReencode: $request->has('allow_force_reencode')
                ? $request->boolean('allow_force_reencode')
                : $current->allowForceReencode,
        )->save();

        $request->enum('queue_order', QueueOrder::class)?->save();

        if ($request->has('schedule')) {
            ConversionSchedule::fromArray(array_replace_recursive(
                ConversionSchedule::current()->toArray(),
                $request->safe()->array('schedule'),
            ))->save();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return back();
    }
}

<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class RestoreDefaultProfilesController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        $restored = Profile::restoreBuiltIns();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $restored > 0
                ? __('Built-in profiles restored to their defaults.')
                : __('Built-in profiles are already at their defaults.'),
        ]);

        return back();
    }
}

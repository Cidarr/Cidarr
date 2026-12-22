<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ResetProfileController extends Controller
{
    public function __invoke(Profile $profile): RedirectResponse
    {
        if (! $profile->resetToDefaults()) {
            throw ValidationException::withMessages([
                'profile' => 'Only built-in profiles can be reset to defaults.',
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name reset to its default settings.', ['name' => $profile->name])]);

        return back();
    }
}

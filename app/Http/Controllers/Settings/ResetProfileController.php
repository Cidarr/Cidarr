<?php

namespace App\Http\Controllers\Settings;

use App\Actions\QueueProfileReanalysis;
use App\Http\Controllers\Controller;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ResetProfileController extends Controller
{
    public function __invoke(Profile $profile, QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        if (! $profile->resetToDefaults()) {
            throw ValidationException::withMessages([
                'profile' => 'Only built-in profiles can be reset to defaults.',
            ]);
        }

        $requeued = $queueProfileReanalysis->forLibrary();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $requeued > 0
                ? __(':name reset to its default settings. Queued :count :files for re-analysis.', ['name' => $profile->name, 'count' => $requeued, 'files' => Str::plural('file', $requeued)])
                : __(':name reset to its default settings.', ['name' => $profile->name]),
        ]);

        return back();
    }
}

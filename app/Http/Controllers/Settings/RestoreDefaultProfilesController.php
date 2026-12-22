<?php

namespace App\Http\Controllers\Settings;

use App\Actions\QueueProfileReanalysis;
use App\Http\Controllers\Controller;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;

class RestoreDefaultProfilesController extends Controller
{
    public function __invoke(QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        $restored = Profile::restoreBuiltIns();
        $requeued = $restored > 0 ? $queueProfileReanalysis->forLibrary() : 0;

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => match (true) {
                $restored > 0 && $requeued > 0 => __('Built-in profiles restored to their defaults. Queued :count :files for re-analysis.', ['count' => $requeued, 'files' => Str::plural('file', $requeued)]),
                $restored > 0 => __('Built-in profiles restored to their defaults.'),
                default => __('Built-in profiles are already at their defaults.'),
            },
        ]);

        return back();
    }
}

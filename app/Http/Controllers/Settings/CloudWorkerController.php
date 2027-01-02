<?php

namespace App\Http\Controllers\Settings;

use App\Actions\DeployCloudWorker;
use App\Actions\RemoveCloudWorker;
use App\Data\EncodingSettings;
use App\Exceptions\ServiceConnectionFailed;
use App\Http\Controllers\Controller;
use App\Support\CloudflareAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

use function Illuminate\Support\defer;

class CloudWorkerController extends Controller
{
    public function store(Request $request, DeployCloudWorker $deployCloudWorker): RedirectResponse
    {
        $settings = EncodingSettings::current();

        $request->validate(
            ['cloud_token' => [Rule::requiredIf(! $settings->usesCloud()), 'nullable', 'string', 'max:255']],
            ['cloud_token.required' => 'Enter a Cloudflare API token.'],
        );

        $token = $request->string('cloud_token')->trim()->toString();

        try {
            CloudflareAccount::connect($token === '' ? $settings->cloudToken : $token);
        } catch (ServiceConnectionFailed $exception) {
            throw ValidationException::withMessages(['cloud_token' => $exception->getMessage()]);
        }

        if ($token !== '') {
            EncodingSettings::saveCloudToken($token);
        }

        DeployCloudWorker::announce();
        defer(fn () => rescue(fn () => $deployCloudWorker->handle(), report: false));

        return back();
    }

    public function destroy(RemoveCloudWorker $removeCloudWorker): RedirectResponse
    {
        try {
            $removeCloudWorker->handle();
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Cloud encoding is removed from your Cloudflare account.')]);
        } catch (ServiceConnectionFailed $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("Cloud encoding is off, but :name couldn't be removed from your Cloudflare account. Delete it in the Cloudflare dashboard. :problem", ['name' => DeployCloudWorker::NAME, 'problem' => $exception->getMessage()])]);
        }

        return back();
    }
}

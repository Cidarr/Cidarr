<?php

namespace App\Http\Controllers\Settings;

use App\Actions\ListHardwareEncoders;
use App\Data\EncodingSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\EncodingSettingsUpdateRequest;
use App\Support\Processor;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class EncodingController extends Controller
{
    public function edit(ListHardwareEncoders $listHardwareEncoders): Response
    {
        $settings = EncodingSettings::current();
        $availableThreads = Processor::threads();

        return Inertia::render('settings/Encoding', [
            'hardwareEncoder' => $settings->hardwareEncoder,
            'hardwareDecoding' => $settings->hardwareDecoding,
            'hardwareFilters' => $settings->hardwareFilters,
            'processorThreads' => $settings->processorThreads < $availableThreads ? $settings->processorThreads : null,
            'availableThreads' => $availableThreads,
            'hardwareEncoders' => $listHardwareEncoders->handle(),
        ]);
    }

    public function update(EncodingSettingsUpdateRequest $request): RedirectResponse
    {
        new EncodingSettings(
            hardwareEncoder: $request->string('hardware_encoder')->toString(),
            hardwareDecoding: $request->boolean('hardware_decoding'),
            hardwareFilters: $request->boolean('hardware_filters'),
            processorThreads: $request->filled('processor_threads') ? $request->integer('processor_threads') : null,
        )->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return back();
    }
}

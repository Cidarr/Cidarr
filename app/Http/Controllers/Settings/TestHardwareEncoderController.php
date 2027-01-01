<?php

namespace App\Http\Controllers\Settings;

use App\Actions\TestHardwareEncoder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\TestHardwareEncoderRequest;
use Illuminate\Http\JsonResponse;

class TestHardwareEncoderController extends Controller
{
    public function __invoke(TestHardwareEncoderRequest $request, TestHardwareEncoder $testHardwareEncoder): JsonResponse
    {
        return response()->json($testHardwareEncoder->handle($request->hardwareEncoder()));
    }
}

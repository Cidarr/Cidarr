<?php

namespace App\Http\Controllers\Settings;

use App\Actions\TestS3Connection;
use App\Exceptions\ServiceConnectionFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\TestServiceConnectionRequest;
use Illuminate\Http\JsonResponse;

class TestServiceConnectionController extends Controller
{
    public function __invoke(TestServiceConnectionRequest $request, TestS3Connection $testS3Connection): JsonResponse
    {
        $settings = $request->s3Settings();

        try {
            $testS3Connection->handle($settings);
        } catch (ServiceConnectionFailed $exception) {
            return response()->json(['successful' => false, 'message' => $exception->getMessage()]);
        }

        return response()->json([
            'successful' => true,
            'message' => "Connected. Cidarr can add, read and delete files in {$settings->bucket}.",
        ]);
    }
}

<?php

namespace App\Http\Controllers\Settings;

use App\Actions\TestMediaServer;
use App\Actions\TestS3Connection;
use App\Exceptions\ServiceConnectionFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\TestServiceConnectionRequest;
use Illuminate\Http\JsonResponse;

class TestServiceConnectionController extends Controller
{
    public function __invoke(TestServiceConnectionRequest $request, TestS3Connection $testS3Connection, TestMediaServer $testMediaServer): JsonResponse
    {
        $type = $request->connectionType();
        $warning = null;

        try {
            if ($type?->isMediaServer()) {
                $warning = $testMediaServer->handle($type, $request->mediaServerSettings());
                $message = $warning === null ? "Connected to {$type->label()}." : "Connected, but {$warning}";
            } else {
                $testS3Connection->handle($request->s3Settings());
                $message = "Connected. Cidarr can add, read and delete files in {$request->s3Settings()->bucket}.";
            }
        } catch (ServiceConnectionFailed $exception) {
            return response()->json(['successful' => false, 'message' => $exception->getMessage()]);
        }

        return response()->json(['successful' => true, 'hasWarning' => $warning !== null, 'message' => $message]);
    }
}

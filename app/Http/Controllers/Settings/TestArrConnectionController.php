<?php

namespace App\Http\Controllers\Settings;

use App\Actions\MapArrPath;
use App\Actions\TestArrConnection;
use App\Data\ArrRootFolder;
use App\Enums\ArrType;
use App\Exceptions\ArrConnectionFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\TestArrConnectionRequest;
use App\Models\ArrConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;

class TestArrConnectionController extends Controller
{
    public function __invoke(
        TestArrConnectionRequest $request,
        ArrType $type,
        TestArrConnection $testArrConnection,
        MapArrPath $mapArrPath,
    ): JsonResponse {
        $connection = $request->filled('connection_id')
            ? ArrConnection::query()->with('pathMappings')->where('type', $type)->findOrFail($request->integer('connection_id'))
            : null;

        $apiKey = $request->filled('api_key')
            ? $request->string('api_key')->toString()
            : ($connection->api_key ?? '');

        try {
            $check = $testArrConnection->handle($type, $request->string('url')->toString(), $apiKey);
        } catch (ArrConnectionFailed $exception) {
            return response()->json(['successful' => false, 'message' => $exception->getMessage()]);
        }

        return response()->json([
            'successful' => true,
            'message' => "Connected to {$check->status->appName} {$check->status->version} (API {$check->apiVersion}).",
            'instanceName' => $check->status->instanceName,
            'rootFolders' => $check->rootFolders->map(function (ArrRootFolder $folder) use ($connection, $mapArrPath): array {
                $localPath = $connection !== null ? $mapArrPath->toLocal($connection, $folder->path) : $folder->path;

                return [
                    'path' => $folder->path,
                    'localPath' => $localPath,
                    'accessible' => $folder->accessible,
                    'existsInCidarr' => File::isDirectory($localPath),
                ];
            })->values(),
        ]);
    }
}

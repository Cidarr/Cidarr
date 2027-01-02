<?php

namespace App\Http\Controllers\Settings;

use App\Data\PlexServerAddress;
use App\Exceptions\ServiceConnectionFailed;
use App\Http\Controllers\Controller;
use App\Support\PlexAccount;
use Illuminate\Http\JsonResponse;

class PlexSignInController extends Controller
{
    public function store(PlexAccount $plexAccount): JsonResponse
    {
        try {
            $pin = $plexAccount->createPin();
        } catch (ServiceConnectionFailed $exception) {
            return response()->json(['error' => $exception->getMessage()]);
        }

        return response()->json(['error' => null, 'pinId' => $pin->id, 'url' => $plexAccount->signInUrl($pin)]);
    }

    public function show(int $pinId, PlexAccount $plexAccount): JsonResponse
    {
        try {
            $token = $plexAccount->tokenFor($pinId);
            $servers = $token === null ? collect() : $plexAccount->servers($token);
        } catch (ServiceConnectionFailed $exception) {
            return response()->json(['error' => $exception->getMessage()]);
        }

        return response()->json([
            'error' => null,
            'token' => $token,
            'servers' => $servers->map(fn (PlexServerAddress $server): array => $server->toArray())->all(),
        ]);
    }
}

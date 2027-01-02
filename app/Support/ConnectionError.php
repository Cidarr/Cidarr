<?php

namespace App\Support;

use Illuminate\Support\Str;
use Saloon\Exceptions\Request\FatalRequestException;

final class ConnectionError
{
    public static function reason(FatalRequestException $exception): string
    {
        return Str::of($exception->getMessage())->after('cURL error ')->after(': ')->before(' (see ')->trim()->rtrim('.')->append('.')->toString(); // Guzzle wraps the cURL message as "cURL error 7: Failed to connect … (see https://curl.haxx.se/…)"
    }
}

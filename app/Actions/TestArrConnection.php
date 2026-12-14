<?php

namespace App\Actions;

use App\Data\ArrConnectionCheck;
use App\Data\ArrSystemStatus;
use App\Enums\ArrType;
use App\Exceptions\ArrConnectionFailed;
use App\Http\Integrations\Arr\ArrConnector;
use App\Http\Integrations\Arr\Requests\GetApiInfo;
use App\Http\Integrations\Arr\Requests\GetRootFolders;
use App\Http\Integrations\Arr\Requests\GetSystemStatus;
use Illuminate\Support\Str;
use JsonException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Exceptions\Request\Statuses\NotFoundException;
use Saloon\Exceptions\Request\Statuses\UnauthorizedException;

final class TestArrConnection
{
    public function handle(ArrType $type, string $url, #[\SensitiveParameter] string $apiKey): ArrConnectionCheck
    {
        $connector = new ArrConnector($url, $apiKey);

        try {
            $apiInfoRequest = new GetApiInfo;
            $apiInfo = $apiInfoRequest->createDtoFromResponse($connector->send($apiInfoRequest));

            if (! $apiInfo->isSupported()) {
                throw new ArrConnectionFailed("{$type->label()} offers API version \"{$apiInfo->current}\", but Cidarr needs v3 or newer.");
            }

            $statusRequest = new GetSystemStatus($apiInfo->current);
            $status = $statusRequest->createDtoFromResponse($connector->send($statusRequest));

            if (! Str::is($type->label(), $status->appName, ignoreCase: true)) {
                throw new ArrConnectionFailed("That address belongs to {$this->appName($status)}, not {$type->label()}.");
            }

            $rootFoldersRequest = new GetRootFolders($apiInfo->current);
            $rootFolders = $rootFoldersRequest->createDtoFromResponse($connector->send($rootFoldersRequest));
        } catch (FatalRequestException $exception) {
            $message = "Can't reach {$url}: {$this->reason($exception)}";

            if (Str::contains($url, ['://localhost', '://127.0.0.1'])) {
                $message .= " If Cidarr runs in Docker, replace localhost with the container name (such as {$type->defaultUrl()}) or host IP.";
            }

            throw new ArrConnectionFailed($message, previous: $exception);
        } catch (UnauthorizedException $exception) {
            throw new ArrConnectionFailed("{$type->label()} rejected the API key. Copy it from {$type->label()}'s Settings → General → Security.", previous: $exception);
        } catch (NotFoundException $exception) {
            throw new ArrConnectionFailed("No {$type->label()} answered at {$url}. Check the address, and include the URL base (such as /{$type->value}) if {$type->label()} uses one.", previous: $exception);
        } catch (RequestException $exception) {
            throw new ArrConnectionFailed("{$url} answered with HTTP {$exception->getStatus()}.", previous: $exception);
        } catch (JsonException $exception) {
            throw new ArrConnectionFailed("{$url} answered, but not like {$type->label()} does. Check the address, and include the URL base (such as /{$type->value}) only if {$type->label()} uses one.", previous: $exception);
        }

        return new ArrConnectionCheck(apiVersion: $apiInfo->current, status: $status, rootFolders: $rootFolders);
    }

    private function appName(ArrSystemStatus $status): string
    {
        return $status->appName === '' ? 'something else' : $status->appName;
    }

    private function reason(FatalRequestException $exception): string
    {
        return Str::of($exception->getMessage())->after('cURL error ')->after(': ')->before(' (see ')->trim()->rtrim('.')->append('.')->toString(); // Guzzle wraps the cURL message as "cURL error 7: Failed to connect … (see https://curl.haxx.se/…)"
    }
}

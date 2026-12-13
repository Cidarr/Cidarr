<?php

namespace App\Actions;

use App\Data\ArrNotification;
use App\Data\WebhookSetupResult;
use App\Enums\ArrType;
use App\Exceptions\ArrConnectionFailed;
use App\Http\Integrations\Arr\Requests\AddNotification;
use App\Http\Integrations\Arr\Requests\GetNotifications;
use App\Http\Integrations\Arr\Requests\UpdateNotification;
use App\Models\ArrConnection;
use Illuminate\Support\Str;
use JsonException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Exceptions\Request\Statuses\NotFoundException;
use Saloon\Exceptions\Request\Statuses\UnauthorizedException;

final class SetupArrWebhook
{
    public const string WEBHOOK_NAME = 'Cidarr';

    public function handle(ArrConnection $connection, string $webhookUrl, bool $forceSave = false): WebhookSetupResult
    {
        $apiVersion = $connection->api_version ?? 'v3';
        $connector = $connection->connector();
        $label = $connection->type->label();

        try {
            $listRequest = new GetNotifications($apiVersion);
            $notifications = $listRequest->createDtoFromResponse($connector->send($listRequest));

            $webhooks = $notifications->filter(fn (ArrNotification $notification): bool => $notification->isWebhook());
            $existing = $webhooks->first(fn (ArrNotification $notification): bool => $notification->pointsToConnection($connection))
                ?? $webhooks->first(fn (ArrNotification $notification): bool => Str::is(self::WEBHOOK_NAME, $notification->name, ignoreCase: true));
            $payload = $this->payload($connection->type, $webhookUrl, $existing->tags ?? []);

            if ($existing !== null) {
                $updateRequest = new UpdateNotification($apiVersion, $existing->id, $payload, $forceSave);
                $saved = $updateRequest->createDtoFromResponse($connector->send($updateRequest));

                return new WebhookSetupResult('updated', $saved);
            }

            $addRequest = new AddNotification($apiVersion, $payload, $forceSave);
            $saved = $addRequest->createDtoFromResponse($connector->send($addRequest));

            return new WebhookSetupResult('created', $saved);
        } catch (FatalRequestException $exception) {
            throw new ArrConnectionFailed("Can't reach {$connection->url}: {$this->reason($exception)}", previous: $exception);
        } catch (UnauthorizedException $exception) {
            throw new ArrConnectionFailed("{$label} rejected the API key. Copy it from {$label}'s Settings → General → Security.", previous: $exception);
        } catch (NotFoundException $exception) {
            throw new ArrConnectionFailed("No {$label} answered at {$connection->url}.", previous: $exception);
        } catch (RequestException $exception) {
            throw new ArrConnectionFailed($this->requestErrorMessage($exception, $label, $webhookUrl), previous: $exception);
        } catch (JsonException $exception) {
            throw new ArrConnectionFailed("{$connection->url} answered, but not like {$label} does.", previous: $exception);
        }
    }

    /**
     * @param  array<int, int>  $tags
     * @return array<string, mixed>
     */
    private function payload(ArrType $type, string $webhookUrl, array $tags): array
    {
        return [
            'name' => self::WEBHOOK_NAME,
            'implementation' => 'Webhook',
            'configContract' => 'WebhookSettings',
            'onGrab' => false,
            'onDownload' => true,
            'onUpgrade' => true,
            'onRename' => true,
            'onHealthIssue' => false,
            'onHealthRestored' => false,
            'onApplicationUpdate' => false,
            'onManualInteractionRequired' => false,
            'includeHealthWarnings' => false,
            'tags' => $tags,
            'fields' => [
                ['name' => 'url', 'value' => $webhookUrl],
                ['name' => 'method', 'value' => 1], // 1 = POST in Sonarr/Radarr's WebhookMethod enum
            ],
            ...match ($type) {
                ArrType::Radarr => [
                    'onMovieAdded' => false,
                    'onMovieDelete' => false,
                    'onMovieFileDelete' => true,
                    'onMovieFileDeleteForUpgrade' => true,
                ],
                ArrType::Sonarr => [
                    'onImportComplete' => false,
                    'onSeriesAdd' => false,
                    'onSeriesDelete' => false,
                    'onEpisodeFileDelete' => true,
                    'onEpisodeFileDeleteForUpgrade' => true,
                ],
            },
        ];
    }

    private function requestErrorMessage(RequestException $exception, string $label, string $webhookUrl): string
    {
        $details = $this->validationErrors($exception);
        $message = $details !== ''
            ? "{$label} rejected the webhook: {$details}"
            : "{$label} answered with HTTP {$exception->getStatus()}.";

        if (Str::contains($webhookUrl, ['://localhost', '://127.0.0.1'])) {
            $message .= " If {$label} runs in Docker, replace localhost with the container name (such as http://cidarr:5656).";
        }

        return $message;
    }

    private function validationErrors(RequestException $exception): string
    {
        try {
            $body = $exception->getResponse()->array();
        } catch (JsonException) {
            return '';
        }

        if (is_string($body['message'] ?? null)) {
            return $body['message'];
        }

        return collect($body)
            ->map(fn (mixed $item): ?string => is_array($item) && is_string($item['errorMessage'] ?? null) ? $item['errorMessage'] : null)
            ->filter(fn (?string $error): bool => $error !== null)
            ->join(' ');
    }

    private function reason(FatalRequestException $exception): string
    {
        return Str::of($exception->getMessage())->after('cURL error ')->after(': ')->before(' (see ')->trim()->rtrim('.')->append('.')->toString();
    }
}

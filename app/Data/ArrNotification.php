<?php

namespace App\Data;

use App\Models\ArrConnection;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;

final readonly class ArrNotification
{
    private const array TRIGGER_KEYS = [
        'onDownload',
        'onUpgrade',
        'onRename',
        'onMovieAdded',
        'onMovieDelete',
        'onMovieFileDelete',
        'onMovieFileDeleteForUpgrade',
        'onSeriesAdd',
        'onSeriesDelete',
        'onEpisodeFileDelete',
        'onEpisodeFileDeleteForUpgrade',
    ];

    /**
     * @param  array<int, int>  $tags
     * @param  array<string, bool>  $triggers
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $implementation,
        public ?string $url,
        public array $tags = [],
        public ?int $method = null,
        public array $triggers = [],
    ) {}

    /**
     * @param  Fluent<string, mixed>  $json
     */
    public static function fromJson(Fluent $json): self
    {
        $fields = $json->collect('fields');

        $urlField = $fields->first(fn (mixed $field): bool => is_array($field) && ($field['name'] ?? null) === 'url');
        $url = is_array($urlField) && is_string($urlField['value'] ?? null)
            ? $urlField['value']
            : null;

        $methodField = $fields->first(fn (mixed $field): bool => is_array($field) && ($field['name'] ?? null) === 'method');
        $method = is_array($methodField) && is_numeric($methodField['value'] ?? null)
            ? (int) $methodField['value']
            : null;

        $tags = $json->collect('tags')
            ->filter(fn (mixed $tag): bool => is_int($tag))
            ->values()
            ->all();

        $triggers = collect(self::TRIGGER_KEYS)
            ->mapWithKeys(fn (string $key): array => [$key => $json->boolean($key)])
            ->all();

        return new self(
            id: $json->integer('id'),
            name: $json->string('name')->toString(),
            implementation: $json->string('implementation')->toString(),
            url: $url,
            tags: $tags,
            method: $method,
            triggers: $triggers,
        );
    }

    public function isWebhook(): bool
    {
        return Str::is('Webhook', $this->implementation, ignoreCase: true);
    }

    public function pointsToConnection(ArrConnection $connection): bool
    {
        if ($this->url === null) {
            return false;
        }

        $path = parse_url($this->url, PHP_URL_PATH);

        return is_string($path) && Str::endsWith(Str::rtrim($path, '/'), "/api/v1/webhook/{$connection->id}");
    }
}

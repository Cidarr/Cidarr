<?php

namespace App\Data;

use Illuminate\Support\Fluent;
use Illuminate\Support\Str;

final readonly class PlexServerAddress
{
    public function __construct(
        public string $label,
        public string $url,
        public bool $isLocal,
    ) {}

    /**
     * @param  Fluent<string, mixed>  $connection
     */
    public static function fromJson(string $serverName, Fluent $connection): self
    {
        $isLocal = $connection->boolean('local');
        $address = $connection->string('address')->toString();
        $host = Str::contains($address, ':') ? "[{$address}]" : $address;

        return new self(
            label: "{$serverName} ({$address}".($isLocal ? '' : ', remote').')',
            url: $isLocal ? "http://{$host}:{$connection->integer('port')}" : $connection->string('uri')->toString(),
            isLocal: $isLocal,
        );
    }

    /**
     * @return array{label: string, url: string}
     */
    public function toArray(): array
    {
        return ['label' => $this->label, 'url' => $this->url];
    }
}

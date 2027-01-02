<?php

namespace App\Data;

use App\Actions\MapArrPath;
use Illuminate\Support\Arr;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;

final readonly class MediaServerSettings
{
    public function __construct(
        public string $url,
        #[\SensitiveParameter] public string $apiKey,
        public string $mapFrom = '',
        public string $mapTo = '',
    ) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        $values = new Fluent($values);

        return new self(
            url: $values->string('url')->trim()->rtrim('/')->toString(),
            apiKey: $values->string('api_key')->trim()->toString(),
            mapFrom: $values->string('map_from')->trim()->toString(),
            mapTo: $values->string('map_to')->trim()->toString(),
        );
    }

    public function toServerPath(string $path): string
    {
        if ($this->mapFrom === '' || ! MapArrPath::isWithin($path, $this->mapFrom)) {
            return $path;
        }

        if (MapArrPath::isWithin($this->mapFrom, $path)) {
            return $this->mapTo;
        }

        $mapped = Str::of($path)
            ->after(MapArrPath::normalize($this->mapFrom))
            ->ltrim('/')
            ->prepend(Str::finish(MapArrPath::normalize($this->mapTo), '/'));

        return Str::contains($this->mapTo, '\\')
            ? $mapped->replace('/', '\\')->toString()
            : $mapped->toString();
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'api_key' => $this->apiKey,
            'map_from' => $this->mapFrom,
            'map_to' => $this->mapTo,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function toArrayWithoutSecret(): array
    {
        return Arr::except($this->toArray(), 'api_key');
    }
}

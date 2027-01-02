<?php

namespace App\Data;

use Illuminate\Support\Fluent;

final readonly class PlexPin
{
    public function __construct(
        public int $id,
        public string $code,
        #[\SensitiveParameter] public ?string $token,
    ) {}

    /**
     * @param  Fluent<string, mixed>  $pin
     */
    public static function fromJson(Fluent $pin): self
    {
        $token = $pin->string('authToken')->toString();

        return new self(
            id: $pin->integer('id'),
            code: $pin->string('code')->toString(),
            token: $token === '' ? null : $token,
        );
    }
}

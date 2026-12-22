<?php

namespace App\Data;

use App\Models\Profile;

final readonly class ResolvedProfile
{
    public function __construct(
        public ?Profile $profile,
        public PlaybackProfile $playback,
        public string $source,
        public ?string $matchedTag = null,
    ) {}
}

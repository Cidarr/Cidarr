<?php

namespace App\Data;

use App\Support\MediaLabel;
use Illuminate\Support\Str;

final readonly class AudioStream
{
    private const array SECONDARY_TITLE_WORDS = [
        'comment', 'coment', 'koment', 'komment', 'коммент', 'コメンタリー', '코멘터리', 'director',
        'descri', 'deskri', 'deskry', 'hörfilm', 'syntolk', 'synstolk',
    ];

    public function __construct(
        public int $index,
        public string $codec,
        public ?string $codecTag,
        public ?string $profile,
        public int $channels,
        public ?string $channelLayout,
        public ?int $sampleRate,
        public ?int $bitRate,
        public ?string $language,
        public ?string $title,
        public Disposition $disposition,
    ) {}

    public function isAacStereo(): bool
    {
        return $this->codec === 'aac'
            && $this->channels <= 2
            && in_array($this->profile, [null, 'LC'], true)
            && in_array($this->sampleRate, [null, 44100, 48000], true);
    }

    public function isSecondary(): bool
    {
        return $this->disposition->comment
            || $this->disposition->visualImpaired
            || $this->disposition->hearingImpaired
            || Str::contains((string) $this->title, self::SECONDARY_TITLE_WORDS, ignoreCase: true);
    }

    public function describe(): string
    {
        $codec = $this->codec === 'aac' && $this->profile !== null && $this->profile !== 'LC'
            ? $this->profile
            : MediaLabel::codec($this->codec);
        $channels = MediaLabel::channels($this->channels, $this->channelLayout);

        return "#{$this->index} ({$codec} {$channels})";
    }
}

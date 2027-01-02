<?php

namespace App\Data;

use App\Support\MediaLabel;
use Illuminate\Support\Str;

final readonly class AudioStream
{
    public const array COMMENTARY_TITLE_WORDS = [
        'comment', 'coment', 'koment', 'komment', 'коммент', 'コメンタリー', '코멘터리', 'director',
    ];

    private const array ACCESSIBILITY_TITLE_WORDS = [
        'descri', 'deskri', 'deskry', 'hörfilm', 'syntolk', 'synstolk',
    ];

    private const array MP4_MUXABLE_CODECS = [
        'aac', 'ac3', 'eac3', 'mp3', 'opus', 'flac', 'alac',
    ];

    private const array FORMAT_TITLE_PATTERNS = [
        '/\b(dolby|true.?hd|atmos\b|dts|dd[p+]?\b|ddp\d|e?.?ac.?3|(he.?)?aac|flac|alac|l?pcm|opus|vorbis|mp[23]|wma|auro.?3d|lossless|hi.?res|hd\b)/iu',
        '/\d\.\d/',
        '/\d\s?(k(bps|b\/s|bit|hz)|bit)/iu',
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

    public function isCommentary(): bool
    {
        return $this->disposition->comment
            || Str::contains((string) $this->title, self::COMMENTARY_TITLE_WORDS, ignoreCase: true);
    }

    public function isAccessibility(): bool
    {
        return $this->disposition->visualImpaired
            || $this->disposition->hearingImpaired
            || Str::contains((string) $this->title, self::ACCESSIBILITY_TITLE_WORDS, ignoreCase: true);
    }

    public function isSecondary(): bool
    {
        return $this->isCommentary() || $this->isAccessibility();
    }

    public function isMp4Muxable(): bool
    {
        return in_array($this->codec, self::MP4_MUXABLE_CODECS, true);
    }

    public function titleAfterConvertingTo(string $format): ?string
    {
        return ! $this->isSecondary() && Str::isMatch(self::FORMAT_TITLE_PATTERNS, (string) $this->title) ? $format : $this->title;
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

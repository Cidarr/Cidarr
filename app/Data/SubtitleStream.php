<?php

namespace App\Data;

use Illuminate\Support\Str;

final readonly class SubtitleStream
{
    private const array TEXT_CODECS = ['subrip', 'ass', 'ssa', 'webvtt', 'mov_text', 'text'];

    private const array FORCED_TITLE_WORDS = ['forced', 'foreign', 'signs'];

    private const string HEARING_IMPAIRED_TITLE_PATTERN = '/\b(sdh|cc|hi|hearing[ -]impaired|hard of hearing|closed captions?)\b/i';

    public function __construct(
        public int $index,
        public string $codec,
        public ?string $language,
        public ?string $title,
        public Disposition $disposition,
    ) {}

    public function isText(): bool
    {
        return in_array($this->codec, self::TEXT_CODECS, true);
    }

    public function isForced(): bool
    {
        return $this->disposition->forced
            || Str::contains((string) $this->title, self::FORCED_TITLE_WORDS, ignoreCase: true);
    }

    public function isHearingImpaired(): bool
    {
        return $this->disposition->hearingImpaired
            || Str::isMatch(self::HEARING_IMPAIRED_TITLE_PATTERN, (string) $this->title);
    }

    public function isCommentary(): bool
    {
        return $this->disposition->comment
            || Str::contains((string) $this->title, AudioStream::COMMENTARY_TITLE_WORDS, ignoreCase: true);
    }
}

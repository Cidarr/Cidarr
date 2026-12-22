<?php

namespace App\Data;

final readonly class Disposition
{
    public function __construct(
        public bool $default = false,
        public bool $forced = false,
        public bool $comment = false,
        public bool $hearingImpaired = false,
        public bool $visualImpaired = false,
        public bool $attachedPicture = false,
    ) {}

    public function forAudio(): string
    {
        return self::ffmpegValue([
            'comment' => $this->comment,
            'visual_impaired' => $this->visualImpaired,
            'hearing_impaired' => $this->hearingImpaired,
        ]);
    }

    public function forCopiedAudio(): string
    {
        return self::ffmpegValue([
            'default' => $this->default,
            'comment' => $this->comment,
            'visual_impaired' => $this->visualImpaired,
            'hearing_impaired' => $this->hearingImpaired,
        ]);
    }

    public function forSubtitles(): string
    {
        return self::ffmpegValue([
            'default' => $this->default,
            'forced' => $this->forced,
            'hearing_impaired' => $this->hearingImpaired,
        ]);
    }

    /**
     * @param  array<string, bool>  $flags
     */
    private static function ffmpegValue(array $flags): string
    {
        $set = collect($flags)->filter()->keys();

        return $set->isEmpty() ? '0' : $set->join('+');
    }
}

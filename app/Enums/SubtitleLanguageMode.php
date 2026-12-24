<?php

namespace App\Enums;

enum SubtitleLanguageMode: string
{
    case All = 'all';
    case Keep = 'keep';
    case Skip = 'skip';
}

<?php

namespace App\Enums;

enum HdrMode: string
{
    case Tonemap = 'tonemap';
    case Keep = 'keep';
}

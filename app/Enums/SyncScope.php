<?php

namespace App\Enums;

enum SyncScope: string
{
    case All = 'all';
    case Converted = 'converted';
}

<?php

namespace App\Enums;

enum UploadTrigger: string
{
    case Import = 'on_import';
    case Conversion = 'on_conversion';
    case Upgrade = 'on_upgrade';
}

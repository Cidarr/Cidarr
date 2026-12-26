<?php

namespace App\Enums;

enum ScheduleMode: string
{
    case Always = 'always';
    case Daily = 'daily';
    case Weekly = 'weekly';
}

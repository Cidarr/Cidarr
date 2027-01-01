<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;

final class Processor
{
    public static function threads(): int
    {
        return max(1, (int) trim(Process::run(['nproc'])->output()));
    }
}

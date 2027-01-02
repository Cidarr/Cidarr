<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('media_files')
            ->where('status', 'direct_play')
            ->update(['status' => 'matches_profile']);
    }
};

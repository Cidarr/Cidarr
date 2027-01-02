<?php

use App\Models\Profile;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Profile::query()
            ->where('smart_quality_target', 97)
            ->get()
            ->each(fn (Profile $profile): bool => $profile->update(['smart_quality_target' => 95]));
    }
};

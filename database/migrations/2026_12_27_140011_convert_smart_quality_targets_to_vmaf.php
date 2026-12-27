<?php

use App\Models\Profile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const int HIGHEST_XPSNR_TARGET = 48;

    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->unsignedSmallInteger('smart_quality_target')->default(95)->change();
        });

        Profile::query()
            ->where('smart_quality_target', '<=', self::HIGHEST_XPSNR_TARGET)
            ->get()
            ->each(fn (Profile $profile): bool => $profile->update([
                'smart_quality_target' => match (true) {
                    $profile->smart_quality_target <= 38 => 90,
                    $profile->smart_quality_target <= 40 => 93,
                    $profile->smart_quality_target <= 42 => 95,
                    default => 97,
                },
            ]));
    }
};

<?php

use App\Models\Profile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string PREVIOUS_YIFY_RULES_HASH = '2dda533abf06bd623ce0d7ed55374b580be009a5416fb9e9cc2dbea5459c974d';

    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->boolean('target_bitrate')->default(false)->after('per_scene_quality');
        });

        $newInstallRulesHash = Profile::computeRulesHash([
            ...Profile::builtinDefinitions()[Profile::BUILTIN_YIFY],
            'target_bitrate' => false,
        ]);

        Profile::query()
            ->where('builtin_key', Profile::BUILTIN_YIFY)
            ->whereIn('rules_hash', [self::PREVIOUS_YIFY_RULES_HASH, $newInstallRulesHash])
            ->first()
            ?->update([
                'target_bitrate' => true,
                'limit_max_bitrate' => false,
                'stereo_bitrate' => 128,
            ]);
    }

    public function down(): void
    {
        Profile::query()
            ->where('target_bitrate', true)
            ->get()
            ->each(fn (Profile $profile): bool => $profile->update(['target_bitrate' => false, 'limit_max_bitrate' => true]));

        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('target_bitrate');
        });
    }
};

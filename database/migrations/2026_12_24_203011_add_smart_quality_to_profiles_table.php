<?php

use App\Models\Profile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->boolean('smart_quality')->default(false)->after('video_crf');
            $table->unsignedSmallInteger('smart_quality_target')->default(42)->after('smart_quality');
        });

        $definitions = Profile::builtinDefinitions();

        foreach ([Profile::BUILTIN_UNIVERSAL, Profile::BUILTIN_MODERN_TV, Profile::BUILTIN_SPACE_SAVER] as $key) {
            $profile = Profile::query()
                ->where('builtin_key', $key)
                ->first();

            if ($profile === null) {
                continue;
            }

            $defaults = $definitions[$key];
            $previousHash = Profile::computeRulesHash([
                ...$defaults,
                'smart_quality' => false,
                'smart_quality_target' => 42,
                'ten_bit' => false,
            ]);

            if ($profile->rules_hash === $previousHash) {
                $profile->update([
                    'smart_quality' => $defaults['smart_quality'],
                    'smart_quality_target' => $defaults['smart_quality_target'],
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn([
                'smart_quality',
                'smart_quality_target',
            ]);
        });
    }
};

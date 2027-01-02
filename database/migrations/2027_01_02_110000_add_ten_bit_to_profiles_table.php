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
            $table->boolean('ten_bit')->default(false)->after('video_codec');
        });

        $definitions = collect(Profile::builtinDefinitions())->where('ten_bit', true);

        Profile::query()
            ->whereIn('builtin_key', $definitions->keys())
            ->whereIn('rules_hash', $definitions->map(fn (array $definition): string => Profile::computeRulesHash([...$definition, 'ten_bit' => false])))
            ->get()
            ->each(fn (Profile $profile): bool => $profile->update(['ten_bit' => true]));
    }

    public function down(): void
    {
        Profile::query()
            ->where('ten_bit', true)
            ->get()
            ->each(fn (Profile $profile): bool => $profile->update(['ten_bit' => false]));

        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('ten_bit');
        });
    }
};

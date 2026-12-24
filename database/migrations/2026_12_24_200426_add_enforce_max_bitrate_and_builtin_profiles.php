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
            $table->boolean('enforce_max_bitrate')->default(false)->after('limit_max_bitrate');
        });

        $universal = Profile::query()->where('builtin_key', Profile::BUILTIN_UNIVERSAL)->first();

        if ($universal !== null && $universal->limit_max_bitrate) {
            $universal->update(['limit_max_bitrate' => false]);
        }

        $columns = array_flip(Schema::getColumnListing('profiles'));

        foreach (Profile::builtinDefinitions() as $key => $defaults) {
            if (Profile::query()->where('builtin_key', $key)->exists()) {
                continue;
            }

            $name = $defaults['name'];
            $suffix = 2;

            while (Profile::query()->where('name', $name)->exists()) {
                $name = "{$defaults['name']} (Default".($suffix > 2 ? " {$suffix}" : '').')';
                $suffix++;
            }

            Profile::query()->create([
                ...array_intersect_key($defaults, $columns),
                'name' => $name,
                'is_default' => false,
            ]);
        }
    }

    public function down(): void
    {
        Profile::query()
            ->whereIn('builtin_key', [
                Profile::BUILTIN_MODERN_TV,
                Profile::BUILTIN_SPACE_SAVER,
                Profile::BUILTIN_YIFY,
            ])
            ->delete();

        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('enforce_max_bitrate');
        });
    }
};

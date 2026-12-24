<?php

use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('subtitle_mode')->default(SubtitleMode::Embedded->value)->after('audio_languages');
            $table->string('subtitle_language_mode')->default(SubtitleLanguageMode::All->value)->after('subtitle_mode');
            $table->json('subtitle_languages')->nullable()->after('subtitle_language_mode');
            $table->boolean('burn_forced_image_subtitles')->default(false)->after('subtitle_languages');
            $table->boolean('drop_ass_subtitles')->default(true)->after('burn_forced_image_subtitles');
            $table->boolean('fix_language_tags')->default(false)->after('drop_ass_subtitles');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn([
                'subtitle_mode',
                'subtitle_language_mode',
                'subtitle_languages',
                'burn_forced_image_subtitles',
                'drop_ass_subtitles',
                'fix_language_tags',
            ]);
        });
    }
};

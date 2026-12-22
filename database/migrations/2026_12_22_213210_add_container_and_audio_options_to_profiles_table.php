<?php

use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('container')->default(ContainerFormat::Mp4->value)->after('is_default');
            $table->string('audio_mode')->default(AudioMode::Universal->value)->after('surround_bitrate');
            $table->boolean('drop_commentary')->default(false)->after('audio_mode');
            $table->boolean('drop_accessibility')->default(false)->after('drop_commentary');
            $table->string('audio_language_mode')->default(AudioLanguageMode::All->value)->after('drop_accessibility');
            $table->json('audio_languages')->nullable()->after('audio_language_mode');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn([
                'container',
                'audio_mode',
                'drop_commentary',
                'drop_accessibility',
                'audio_language_mode',
                'audio_languages',
            ]);
        });
    }
};

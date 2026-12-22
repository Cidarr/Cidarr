<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->json('arr_tags')->nullable()->after('surround_bitrate');
        });

        Schema::table('movies', function (Blueprint $table) {
            $table->foreignId('profile_id')->nullable()->after('media_file_id')->constrained('profiles')->nullOnDelete();
            $table->json('arr_tags')->nullable()->after('arr_monitored');
        });

        Schema::table('series', function (Blueprint $table) {
            $table->foreignId('profile_id')->nullable()->after('arr_id')->constrained('profiles')->nullOnDelete();
            $table->json('arr_tags')->nullable()->after('arr_monitored');
        });

        Schema::table('media_files', function (Blueprint $table) {
            $table->foreignId('profile_id')->nullable()->after('status')->constrained('profiles')->nullOnDelete();
            $table->string('profile_rules_hash', 64)->nullable()->after('profile_id');
        });
    }

    public function down(): void
    {
        Schema::table('media_files', function (Blueprint $table) {
            $table->dropConstrainedForeignId('profile_id');
            $table->dropColumn('profile_rules_hash');
        });

        Schema::table('series', function (Blueprint $table) {
            $table->dropConstrainedForeignId('profile_id');
            $table->dropColumn('arr_tags');
        });

        Schema::table('movies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('profile_id');
            $table->dropColumn('arr_tags');
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('arr_tags');
        });
    }
};

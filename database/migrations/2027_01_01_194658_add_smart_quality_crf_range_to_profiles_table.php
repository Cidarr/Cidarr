<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->unsignedSmallInteger('smart_quality_min_crf')->nullable()->after('smart_quality_target');
            $table->unsignedSmallInteger('smart_quality_max_crf')->nullable()->after('smart_quality_min_crf');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['smart_quality_min_crf', 'smart_quality_max_crf']);
        });
    }
};

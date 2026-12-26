<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversions', function (Blueprint $table) {
            $table->boolean('is_import')->default(false)->after('force_reencode');
            $table->unsignedInteger('priority')->default(0)->after('is_import');
            $table->boolean('convert_now')->default(false)->after('priority');
        });
    }

    public function down(): void
    {
        Schema::table('conversions', function (Blueprint $table) {
            $table->dropColumn(['is_import', 'priority', 'convert_now']);
        });
    }
};

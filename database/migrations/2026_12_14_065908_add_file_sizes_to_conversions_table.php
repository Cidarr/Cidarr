<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversions', function (Blueprint $table) {
            $table->unsignedBigInteger('size_before')->nullable()->after('speed');
            $table->unsignedBigInteger('size_after')->nullable()->after('size_before');
        });
    }

    public function down(): void
    {
        Schema::table('conversions', function (Blueprint $table) {
            $table->dropColumn(['size_before', 'size_after']);
        });
    }
};

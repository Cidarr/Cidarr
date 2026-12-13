<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('arr_connections', function (Blueprint $table) {
            $table->timestamp('syncing_at')->nullable()->after('enabled');
            $table->timestamp('last_synced_at')->nullable()->after('syncing_at');
        });
    }

    public function down(): void
    {
        Schema::table('arr_connections', function (Blueprint $table) {
            $table->dropColumn(['syncing_at', 'last_synced_at']);
        });
    }
};

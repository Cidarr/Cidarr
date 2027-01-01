<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('service_connections', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->string('name')->unique();
            $table->boolean('enabled')->default(true);
            $table->boolean('on_import')->default(false);
            $table->boolean('on_conversion')->default(false);
            $table->boolean('on_upgrade')->default(false);
            $table->boolean('on_rename')->default(false);
            $table->boolean('on_delete')->default(false);
            $table->text('settings');
            $table->text('error')->nullable();
            $table->unsignedInteger('escalation_level')->default(0);
            $table->timestamp('disabled_till')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_connections');
    }
};

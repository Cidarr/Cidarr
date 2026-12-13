<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('episodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('series_id')->constrained('series')->cascadeOnDelete();
            $table->unsignedBigInteger('arr_id');
            $table->foreignId('media_file_id')->nullable()->constrained('media_files')->nullOnDelete();
            $table->unsignedSmallInteger('season_number');
            $table->unsignedSmallInteger('episode_number');
            $table->string('title')->nullable();
            $table->text('overview')->nullable();
            $table->timestamp('air_date_utc')->nullable();
            $table->boolean('arr_monitored')->default(true);
            $table->boolean('managed')->default(true)->index();
            $table->timestamps();

            $table->unique(['series_id', 'arr_id']);
            $table->index(['series_id', 'season_number', 'episode_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('episodes');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('arr_connection_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('arr_id');
            $table->string('title');
            $table->string('sort_title')->index();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('network')->nullable();
            $table->string('status')->nullable();
            $table->string('series_type')->nullable();
            $table->text('overview')->nullable();
            $table->unsignedBigInteger('tvdb_id')->nullable();
            $table->string('imdb_id')->nullable();
            $table->string('title_slug')->nullable();
            $table->string('poster_url')->nullable();
            $table->string('path')->nullable();
            $table->string('root_folder_path')->nullable();
            $table->boolean('arr_monitored')->default(true);
            $table->boolean('managed')->default(true)->index();
            $table->timestamp('added_at')->nullable();
            $table->timestamps();

            $table->unique(['arr_connection_id', 'arr_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('series');
    }
};

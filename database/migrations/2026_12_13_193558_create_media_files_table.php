<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('arr_connection_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('arr_file_id');
            $table->string('arr_path');
            $table->string('path')->index();
            $table->string('quality')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedBigInteger('file_mtime')->nullable();
            $table->string('status')->default('pending')->index();
            $table->json('media_info')->nullable();
            $table->json('checks')->nullable();
            $table->json('planned_steps')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('analysed_at')->nullable();
            $table->timestamps();

            $table->unique(['arr_connection_id', 'arr_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_files');
    }
};

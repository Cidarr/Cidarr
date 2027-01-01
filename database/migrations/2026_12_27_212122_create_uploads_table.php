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
        Schema::create('uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('arr_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('path');
            $table->string('status');
            $table->boolean('is_removal')->default(false);
            $table->boolean('cancel_requested')->default(false);
            $table->unsignedInteger('priority')->default(0);
            $table->unsignedInteger('attempts')->default(0);
            $table->string('object_key')->nullable();
            $table->json('objects')->nullable();
            $table->unsignedBigInteger('stored_size')->default(0);
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedBigInteger('file_mtime')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedBigInteger('bytes_done')->default(0);
            $table->unsignedBigInteger('speed')->nullable();
            $table->json('unfinished')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['service_connection_id', 'path']);
            $table->index(['service_connection_id', 'status']);
            $table->index(['service_connection_id', 'object_key']);
            $table->index('path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('uploads');
    }
};

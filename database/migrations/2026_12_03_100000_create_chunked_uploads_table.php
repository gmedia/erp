<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chunked_uploads', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 64);
            $table->string('original_name', 255);
            $table->unsignedBigInteger('total_size');
            $table->unsignedInteger('total_chunks');
            $table->unsignedInteger('received_chunks')->default(0);
            $table->string('status', 20)->default('uploading');
            $table->string('mime_type', 127)->nullable();
            $table->string('stored_path', 512)->nullable();
            $table->string('promoted_path', 512)->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });

        Schema::create('chunked_upload_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('upload_id')->constrained('chunked_uploads')->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->unsignedInteger('size');
            $table->timestamps();

            $table->unique(['upload_id', 'chunk_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chunked_upload_chunks');
        Schema::dropIfExists('chunked_uploads');
    }
};

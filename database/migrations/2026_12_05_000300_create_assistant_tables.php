<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skema dasar Asisten AI (F0b-1, rancangan v4 §3.4, §5, temuan B9 & B11).
 *
 * Urutan create mengikuti ketergantungan FK; down() membalik urutan tersebut.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 255)->nullable();
            $table->string('locale', 10)->default('id');
            $table->json('page_context')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('content_purged_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'last_message_at']);
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('conversation_id')->constrained('assistant_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 20);
            $table->longText('content')->nullable();
            $table->string('status', 20)->default('queued');
            $table->string('finish_reason', 50)->nullable();
            $table->string('error_code', 100)->nullable();
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->boolean('tokens_estimated')->default(false);
            $table->string('model', 120)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('assistant_tool_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('assistant_messages')->cascadeOnDelete();
            $table->string('tool', 100);
            $table->json('arguments')->nullable();
            $table->string('status', 30);
            $table->unsignedInteger('row_count')->nullable();
            $table->string('denied_reason', 100)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();

            $table->index(['tool', 'created_at']);
        });

        Schema::create('assistant_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('assistant_messages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->tinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->unique(['message_id', 'user_id']);
        });

        Schema::create('assistant_knowledge_chunks', function (Blueprint $table) {
            $table->id();
            $table->string('source', 255);
            $table->string('anchor', 255)->nullable();
            $table->string('heading', 255);
            $table->longText('content');
            $table->string('locale', 10)->default('id');
            $table->char('hash', 64)->unique();
            $table->timestamps();

            $table->index(['source']);
        });

        Schema::create('assistant_usage_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedBigInteger('tokens_in')->default(0);
            $table->unsignedBigInteger('tokens_out')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_usage_daily');
        Schema::dropIfExists('assistant_knowledge_chunks');
        Schema::dropIfExists('assistant_feedback');
        Schema::dropIfExists('assistant_tool_calls');
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
    }
};

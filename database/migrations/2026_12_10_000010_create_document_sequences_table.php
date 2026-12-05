<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('document_type', 64);
            $table->string('prefix', 32);
            $table->string('format_pattern', 100)->default('{PREFIX}-{YYYY}-{SEQ}');
            $table->string('period_key', 16)->default('ALL');
            $table->string('reset_policy', 16)->default('yearly');
            $table->unsignedTinyInteger('padding')->default(6);
            $table->unsignedBigInteger('last_number')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'branch_id', 'document_type', 'period_key'], 'doc_seq_number_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
    }
};

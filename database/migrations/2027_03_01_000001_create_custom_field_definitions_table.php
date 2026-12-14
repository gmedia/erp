<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Definisi field kustom bertipe (T6A-PR1, #1413). Hanya metadata: nilai per record dan tabel dinamis
 * sengaja TIDAK dibuat di PR ini (PR2). Entity dibatasi whitelist di model, bukan tabel user.
 * Semua FK memakai RESTRICT (aturan zero-rework: tidak ada nullOnDelete pada FK tenant).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('custom_field_definitions')) {
            return;
        }

        Schema::create('custom_field_definitions', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('entity', 60);
            $table->string('code', 60);
            $table->string('label', 150);
            $table->string('type', 20);
            $table->json('options')->nullable();
            $table->json('validation')->nullable();
            $table->boolean('required')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'entity', 'code']);
            $table->index(['company_id', 'entity', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_field_definitions');
    }
};

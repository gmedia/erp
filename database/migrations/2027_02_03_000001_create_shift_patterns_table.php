<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pola rotasi shift (T6D-PR5, #1395).
 *
 * `pattern` berisi array hari siklus: `[{day, work_shift_id|null, is_off}]`. Validasi isi JSON dilakukan
 * di FormRequest; kolom ini tidak menyimpan referensi FK ke `work_shifts` (dicek saat generate rotasi).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_patterns', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('name', 120);
            $table->unsignedSmallInteger('cycle_days');
            $table->json('pattern');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'name'], 'shift_patterns_company_name_unique');
            $table->index(['branch_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_patterns');
    }
};

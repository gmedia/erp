<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aturan auto-match rekonsiliasi bank (T5B-PR9, #1301).
 *
 * Aturan bersifat data-driven per perusahaan. `bank_account_id` null berarti aturan
 * berlaku untuk semua rekening bank perusahaan; bila diisi, aturan hanya berlaku untuk
 * rekening tersebut. Toleransi tanggal dibatasi 0..30 hari agar jendela pencarian
 * kandidat tetap terbatas, dan toleransi nominal disimpan sebagai decimal(18,2) supaya
 * pembandingan selalu memakai BCMath (tanpa float).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_reconciliation_rules', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('bank_account_id')
                ->nullable()
                ->constrained('accounts')
                ->restrictOnDelete();
            $table->string('name');
            $table->integer('priority')->default(100);
            $table->boolean('is_active')->default(true);
            $table->unsignedTinyInteger('date_tolerance_days')->default(3);
            $table->decimal('amount_tolerance', 18, 2)->default('0.00');
            $table->string('reference_pattern')->nullable();
            $table->string('description_keyword')->nullable();
            $table->boolean('auto_confirm_exact')->default(false);
            $table->timestamps();

            $table->index(['company_id', 'priority'], 'bank_reconciliation_rules_company_priority_index');
            $table->index(['company_id', 'is_active'], 'bank_reconciliation_rules_company_active_index');
            $table->index('bank_account_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_reconciliation_rules');
    }
};

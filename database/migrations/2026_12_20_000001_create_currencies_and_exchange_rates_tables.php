<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi multi-currency FX (#990, T2A-PR1).
 *
 * - `currencies`: master mata uang. Base IDR; mata uang lain nonaktif sampai diaktifkan.
 * - `exchange_rates`: kurs bertanggal efektif. Dua jenis dipisah ketat (tidak ada fallback
 *   antar jenis): `commercial_psak10` (PSAK 10, akuntansi) dan `tax_kmk` (KMK, pajak).
 *
 * Keunikan (company, branch, from, to, rate_type, effective_from) dijaga oleh kolom virtual
 * `company_scope_key = COALESCE(company_id, 0)` dan `branch_scope_key = COALESCE(branch_id, 0)`,
 * karena NULL tidak dianggap sama oleh unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->string('code', 3)->unique();
            $table->string('name', 100);
            $table->string('symbol', 16);
            $table->unsignedTinyInteger('decimal_places')->default(2);
            $table->boolean('is_base')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('exchange_rates', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->string('from_currency', 3);
            $table->string('to_currency', 3)->default('IDR');
            $table->string('rate_type', 32);
            $table->decimal('rate', 18, 6);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('source', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unsignedBigInteger('company_scope_key')->virtualAs('COALESCE(company_id, 0)');
            $table->unsignedBigInteger('branch_scope_key')->virtualAs('COALESCE(branch_id, 0)');

            $table->index(
                ['from_currency', 'to_currency', 'rate_type', 'effective_from', 'effective_to'],
                'exchange_rates_lookup_idx',
            );
            $table->unique(
                ['company_scope_key', 'branch_scope_key', 'from_currency', 'to_currency', 'rate_type', 'effective_from'],
                'exchange_rates_period_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('currencies');
    }
};

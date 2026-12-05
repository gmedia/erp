<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master pajak data-driven (#958, T1A-PR1).
 * Tarif, faktor DPP, dan akun GL disimpan sebagai data bertanggal efektif, bukan konstanta kode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_groups', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->string('code', 64)->unique();
            $table->string('name', 150);
            $table->string('tax_category', 32);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tax_rules', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('tax_group_id')->constrained('tax_groups')->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name', 150);
            $table->string('tax_type', 32);
            $table->string('tax_object_code', 32)->nullable();
            $table->decimal('rate_percent', 8, 4);
            $table->string('dpp_basis_type', 32)->default('full_price');
            $table->decimal('dpp_multiplier', 12, 8)->default(1.00000000);
            $table->json('calculation_formula')->nullable();
            $table->boolean('is_inclusive')->default(false);
            $table->boolean('is_withholding')->default(false);
            $table->boolean('is_creditable')->default(true);
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('consultant_approved_at')->nullable();
            $table->string('consultant_approved_by_name', 150)->nullable();
            $table->string('consultant_license_ref', 100)->nullable();
            $table->text('u6_verification_notes')->nullable();
            $table->timestamps();

            $table->index(['tax_group_id', 'effective_from', 'effective_to', 'is_active'], 'tax_rules_group_effective_idx');
            $table->index(['tax_type', 'effective_from', 'effective_to'], 'tax_rules_type_effective_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rules');
        Schema::dropIfExists('tax_groups');
    }
};

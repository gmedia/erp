<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deterministic Sales Promotions & Coupon Engine (#2302).
 *
 * Aditif: empat tabel baru untuk promosi, target kategori/produk, kupon, dan riwayat redemption.
 * FK tenant (`company_id`, `branch_id`) memakai restrictOnDelete; anak milik promosi memakai
 * cascadeOnDelete, sedangkan rujukan opsional (aktor, pelanggan, kupon pada riwayat) memakai
 * nullOnDelete agar audit redemption tetap tersimpan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_promotions', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('code', 60);
            $table->string('name', 180);
            $table->text('description')->nullable();
            $table->string('discount_type', 16);
            $table->decimal('discount_value', 18, 4);
            $table->decimal('max_discount_amount', 18, 4)->nullable();
            $table->decimal('min_subtotal', 18, 4)->default(0);
            $table->string('applies_to', 16)->default('all');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('max_total_uses')->nullable();
            $table->unsignedInteger('max_uses_per_customer')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->boolean('is_stackable')->default(false);
            $table->integer('priority')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('requires_coupon')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code'], 'sales_promotions_company_code_unique');
            $table->index(['company_id', 'is_active', 'starts_at', 'ends_at'], 'sales_promotions_company_window_idx');
            $table->index(['company_id', 'branch_id'], 'sales_promotions_company_branch_idx');
        });

        Schema::create('sales_promotion_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_promotion_id')->constrained('sales_promotions')->cascadeOnDelete();
            $table->string('target_type', 16);
            $table->unsignedBigInteger('target_id');
            $table->timestamps();

            $table->unique(
                ['sales_promotion_id', 'target_type', 'target_id'],
                'sales_promotion_targets_unique',
            );
            $table->index(['target_type', 'target_id'], 'sales_promotion_targets_lookup_idx');
        });

        Schema::create('sales_promotion_coupons', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('sales_promotion_id')->constrained('sales_promotions')->cascadeOnDelete();
            $table->string('code', 60);
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'sales_promotion_coupons_company_code_unique');
            $table->index(['sales_promotion_id', 'is_active'], 'sales_promotion_coupons_promo_active_idx');
        });

        Schema::create('sales_promotion_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('sales_promotion_id')->constrained('sales_promotions')->restrictOnDelete();
            $table->foreignId('sales_promotion_coupon_id')
                ->nullable()
                ->constrained('sales_promotion_coupons')
                ->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('reference_type', 64)->default('manual');
            $table->string('reference_code', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->decimal('discount_amount', 18, 4);
            $table->timestamp('redeemed_at');
            $table->foreignId('redeemed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['company_id', 'sales_promotion_id', 'redeemed_at'],
                'sales_promotion_redemptions_audit_idx',
            );
            $table->index(
                ['company_id', 'customer_id', 'sales_promotion_id'],
                'sales_promotion_redemptions_customer_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_promotion_redemptions');
        Schema::dropIfExists('sales_promotion_coupons');
        Schema::dropIfExists('sales_promotion_targets');
        Schema::dropIfExists('sales_promotions');
    }
};

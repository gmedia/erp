<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Penawaran penjualan O2C (T1B-PR4, blueprint §3.2 #2).
 * Header dan baris item; harga dan pajak baris diisi oleh StoreSalesQuotationAction.
 */
return new class extends Migration
{
    private const COMPANY_ID = 1;

    private const DOCUMENT_TYPE = 'sales_quotation';

    private const PERIOD_ALL = 'ALL';

    public function up(): void
    {
        Schema::create('sales_quotations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('quotation_number', 64)->unique();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->date('quotation_date');
            $table->date('valid_until')->nullable();
            $table->string('currency', 3)->default('IDR');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->string('status', 32)->default('draft');
            $table->string('payment_terms', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'status'], 'sales_quotations_branch_status_idx');
            $table->index(['customer_id', 'status'], 'sales_quotations_customer_status_idx');
        });

        Schema::create('sales_quotation_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_quotation_id')->constrained('sales_quotations')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('item_type', 24)->default('stockable');
            $table->foreignId('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('description', 500);
            $table->decimal('quantity', 15, 2);
            $table->decimal('unit_price', 15, 2);
            $table->string('price_source', 24)->default('manual_override');
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->foreignId('tax_group_id')->nullable()->constrained('tax_groups')->nullOnDelete();
            $table->foreignId('tax_rule_id')->nullable()->constrained('tax_rules')->nullOnDelete();
            $table->decimal('tax_percent', 8, 4)->default(0);
            $table->boolean('is_tax_inclusive')->default(false);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('line_total', 15, 2)->default(0);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $this->seedDefaultDocumentSequence();
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_quotation_items');
        Schema::dropIfExists('sales_quotations');

        DB::table('document_sequences')
            ->where('company_id', self::COMPANY_ID)
            ->whereNull('branch_id')
            ->where('document_type', self::DOCUMENT_TYPE)
            ->where('period_key', self::PERIOD_ALL)
            ->where('last_number', 0)
            ->delete();
    }

    /**
     * Definisi nomor default `SQ-YYYY-000001`. Idempoten: baris yang sudah ada dibiarkan apa adanya
     * agar konfigurasi yang diubah admin tidak tertimpa saat migrasi dijalankan ulang.
     */
    private function seedDefaultDocumentSequence(): void
    {
        $exists = DB::table('document_sequences')
            ->where('company_id', self::COMPANY_ID)
            ->whereNull('branch_id')
            ->where('document_type', self::DOCUMENT_TYPE)
            ->where('period_key', self::PERIOD_ALL)
            ->exists();

        if ($exists) {
            return;
        }

        $now = now();

        DB::table('document_sequences')->insert([
            'ulid' => (string) Str::ulid(),
            'company_id' => self::COMPANY_ID,
            'branch_id' => null,
            'document_type' => self::DOCUMENT_TYPE,
            'prefix' => 'SQ',
            'format_pattern' => '{PREFIX}-{YYYY}-{SEQ}',
            'period_key' => self::PERIOD_ALL,
            'reset_policy' => 'yearly',
            'padding' => 6,
            'last_number' => 0,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-supplier Request for Quotation (RFQ) and quote comparison (#2300).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_rfqs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('purchase_request_id')->nullable()->constrained('purchase_requests')->nullOnDelete();
            $table->string('number', 64);
            $table->string('title', 255);
            $table->string('currency_code', 3)->default('IDR');
            $table->date('due_date');
            $table->string('status', 20)->default('draft');
            $table->foreignId('awarded_supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('awarded_purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('awarded_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'number'], 'purchase_rfq_number_unique');
            $table->index(['company_id', 'status']);
            $table->index('branch_id');
            $table->index('purchase_request_id');
        });

        Schema::create('purchase_rfq_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_rfq_id')->constrained('purchase_rfqs')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->text('description');
            $table->decimal('quantity', 18, 4);
            $table->decimal('target_unit_price', 18, 4)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('purchase_rfq_id');
            $table->index('product_id');
        });

        Schema::create('purchase_rfq_suppliers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_rfq_id')->constrained('purchase_rfqs')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->string('status', 20)->default('invited');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['purchase_rfq_id', 'supplier_id'], 'purchase_rfq_supplier_unique');
        });

        Schema::create('purchase_rfq_quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_rfq_id')->constrained('purchase_rfqs')->cascadeOnDelete();
            $table->foreignId('purchase_rfq_supplier_id')->constrained('purchase_rfq_suppliers')->cascadeOnDelete();
            $table->foreignId('purchase_rfq_item_id')->constrained('purchase_rfq_items')->cascadeOnDelete();
            $table->decimal('unit_price', 18, 4);
            $table->unsignedInteger('lead_time_days')->nullable();
            $table->date('validity_date')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_selected')->default(false);
            $table->timestamps();

            $table->unique(
                ['purchase_rfq_supplier_id', 'purchase_rfq_item_id'],
                'purchase_rfq_quote_supplier_item_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_rfq_quotes');
        Schema::dropIfExists('purchase_rfq_suppliers');
        Schema::dropIfExists('purchase_rfq_items');
        Schema::dropIfExists('purchase_rfqs');
    }
};

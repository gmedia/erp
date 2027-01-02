<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opt-in demand forecast replenishment runs (#2355): audit trail linking forecast-driven
 * draft PurchaseRequest / PurchaseRfq creation with idempotency and tenant scoping.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demand_forecast_replenishment_runs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('target_type', 20);
            $table->foreignId('purchase_request_id')->nullable()->constrained('purchase_requests')->restrictOnDelete();
            $table->foreignId('purchase_rfq_id')->nullable()->constrained('purchase_rfqs')->restrictOnDelete();
            $table->string('idempotency_key', 191);
            $table->unsignedInteger('item_count');
            $table->decimal('total_requested_qty', 18, 4);
            $table->json('forecast_params_json')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('executed_at');
            $table->timestamps();

            $table->unique(['company_id', 'idempotency_key'], 'dfrr_company_idempotency_unique');
            $table->index(['company_id', 'branch_id', 'executed_at'], 'df_replenishment_company_branch_exec_idx');
            $table->index('target_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demand_forecast_replenishment_runs');
    }
};

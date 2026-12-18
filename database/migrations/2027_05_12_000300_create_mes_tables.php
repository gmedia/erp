<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel Shop-Floor Tablet MES (T9B-PR7, #1684): sesi kerja operator per work center dan
 * ledger event idempoten dari tablet lantai pabrik. Seluruh FK domain memakai
 * `restrictOnDelete()`; hanya log anak sesi yang memakai `cascadeOnDelete()` dan
 * `created_by` yang boleh `nullOnDelete()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mes_work_sessions', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained('production_orders')->restrictOnDelete();
            $table->foreignId('bom_routing_operation_id')->nullable()->constrained('bom_routing_operations')->restrictOnDelete();
            $table->foreignId('work_center_id')->constrained('work_centers')->restrictOnDelete();
            $table->foreignId('operator_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('status', 24)->default('active');
            $table->timestamp('started_at');
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('accumulated_active_seconds')->default(0);
            $table->decimal('reported_good_qty', 15, 4)->default('0.0000');
            $table->decimal('reported_scrap_qty', 15, 4)->default('0.0000');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'status', 'work_center_id'], 'mes_sessions_company_status_wc_idx');
        });

        Schema::create('mes_operation_logs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('mes_work_session_id')->nullable()->constrained('mes_work_sessions')->cascadeOnDelete();
            $table->foreignId('production_order_id')->constrained('production_orders')->restrictOnDelete();
            $table->foreignId('bom_routing_operation_id')->nullable()->constrained('bom_routing_operations')->restrictOnDelete();
            $table->foreignId('work_center_id')->constrained('work_centers')->restrictOnDelete();
            $table->foreignId('operator_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('client_event_uuid', 64);
            $table->string('event_type', 32);
            $table->string('payload_hash', 64);
            $table->decimal('good_qty', 15, 4)->default('0.0000');
            $table->decimal('scrap_qty', 15, 4)->default('0.0000');
            $table->string('scrap_reason_code', 48)->nullable();
            $table->string('scanned_gs1_raw', 255)->nullable();
            $table->foreignId('resolved_product_lot_id')->nullable()->constrained('product_lots')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'client_event_uuid'], 'mes_op_logs_company_client_uuid_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mes_operation_logs');
        Schema::dropIfExists('mes_work_sessions');
    }
};

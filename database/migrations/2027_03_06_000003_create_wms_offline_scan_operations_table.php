<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ledger operasi pemindaian RF WMS offline (Track 7C PR2, #1587).
 *
 * Satu baris menyimpan hasil idempoten per `(company_id, client_operation_id)` beserta
 * snapshot respons (`response_payload`) untuk replay tanpa menggandakan movement atau
 * mengonsumsi reservasi dua kali. Seluruh FK memakai RESTRICT agar data referensi yang
 * masih dirujuk ledger tidak dapat dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wms_offline_scan_operations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('client_operation_id', 64);
            $table->string('operation_type', 20);
            $table->string('target_ulid', 64)->nullable();
            $table->foreignId('pick_task_id')
                ->nullable()
                ->constrained('warehouse_pick_tasks')
                ->restrictOnDelete();
            $table->foreignId('reservation_id')
                ->nullable()
                ->constrained('wms_pick_reservations')
                ->restrictOnDelete();
            $table->foreignId('warehouse_bin_id')
                ->constrained('warehouse_bins')
                ->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_lot_id')
                ->nullable()
                ->constrained('product_lots')
                ->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('applied_quantity', 18, 4)->default(0);
            $table->string('scanned_barcode', 255)->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->string('status', 20)->default('applied');
            $table->string('resolution_strategy', 20)->nullable();
            $table->string('supersedes_operation_id', 64)->nullable();
            $table->json('response_payload')->nullable();
            $table->foreignId('performed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(
                ['company_id', 'client_operation_id'],
                'wms_offline_scan_operations_company_client_uniq',
            );
            $table->index(
                ['company_id', 'warehouse_id', 'status'],
                'wms_offline_scan_operations_company_warehouse_status_idx',
            );
            $table->index(
                ['company_id', 'warehouse_bin_id', 'product_id', 'product_lot_id'],
                'wms_offline_scan_operations_bin_lot_idx',
            );
            $table->index(['pick_task_id', 'status'], 'wms_offline_scan_operations_task_status_idx');
            $table->index(['reservation_id', 'status'], 'wms_offline_scan_operations_reservation_status_idx');
            $table->index(['branch_id', 'warehouse_id'], 'wms_offline_scan_operations_branch_warehouse_idx');
            $table->index('supersedes_operation_id', 'wms_offline_scan_operations_supersedes_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wms_offline_scan_operations');
    }
};

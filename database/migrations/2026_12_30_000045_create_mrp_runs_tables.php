<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MRP Run (Phase 4, T4B-PR4, #1096): hasil perhitungan kebutuhan bersih material yang tidak berubah
 * (`mrp_runs` + `mrp_run_lines`) dan rekomendasi draf PR/Perintah Produksi.
 *
 * - `mrp_runs.warehouse_id` null = seluruh gudang dalam cakupan cabang pengguna.
 * - Garis `mrp_run_lines` unik per (run, produk, gudang). Produk dan gudang memakai `restrictOnDelete`
 *   agar riwayat perhitungan tidak hilang; dokumen hasil rekomendasi memakai `nullOnDelete`.
 * - Izin `mrp_run`, `mrp_run.create`, `mrp_run.generate` sudah ditanam migrasi `000040`; migrasi ini
 *   memastikannya idempoten (`updateOrCreate`) sehingga urutan eksekusi tidak berpengaruh.
 *
 * down(): tabel anak dilepas lebih dulu (FK) agar aman di InnoDB/MariaDB.
 */
return new class extends Migration
{
    private const RUNS = 'mrp_runs';

    private const LINES = 'mrp_run_lines';

    private const LINE_UNIQUE = 'mrp_run_lines_run_product_warehouse_unique';

    public function up(): void
    {
        $this->createRuns();
        $this->createLines();
        $this->ensurePermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists(self::LINES);
        Schema::dropIfExists(self::RUNS);
    }

    private function createRuns(): void
    {
        if (Schema::hasTable(self::RUNS)) {
            return;
        }

        Schema::create(self::RUNS, function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('run_number', 50)->unique();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->date('horizon_date');
            $table->enum('status', ['completed', 'recommendations_generated'])->default('completed');
            $table->unsignedInteger('total_items_analyzed')->default(0);
            $table->unsignedInteger('shortage_items_count')->default(0);
            $table->unsignedInteger('generated_pr_count')->default(0);
            $table->unsignedInteger('generated_mo_count')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'horizon_date'], 'mrp_runs_branch_horizon_idx');
            $table->index(['company_id', 'branch_id', 'horizon_date'], 'mrp_runs_company_branch_horizon_idx');
        });
    }

    private function createLines(): void
    {
        if (Schema::hasTable(self::LINES)) {
            return;
        }

        Schema::create(self::LINES, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mrp_run_id')->constrained(self::RUNS)->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();

            foreach ([
                'so_gross_demand_qty', 'mo_gross_demand_qty', 'gross_demand_qty', 'on_hand_qty', 'reserved_qty',
                'inbound_po_qty', 'inbound_mo_qty', 'min_qty', 'net_available_qty', 'net_shortage_qty',
            ] as $column) {
                $table->decimal($column, 15, 4)->default(0);
            }

            $table->enum('recommended_action', ['none', 'purchase_request', 'production_order'])->default('none');
            $table->foreignId('bom_version_id')->nullable()->constrained('bom_versions')->nullOnDelete();
            $table->foreignId('generated_purchase_request_id')->nullable()->constrained('purchase_requests')->nullOnDelete();
            $table->foreignId('generated_production_order_id')->nullable()->constrained('production_orders')->nullOnDelete();
            $table->timestamps();

            $table->unique(['mrp_run_id', 'product_id', 'warehouse_id'], self::LINE_UNIQUE);
        });
    }

    private function ensurePermissions(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => 'mrp_run'],
            ['display_name' => 'Perencanaan Kebutuhan Material (MRP)', 'parent_id' => null],
        );

        foreach (['mrp_run.create' => 'Buat MRP Run', 'mrp_run.generate' => 'Hasilkan Rekomendasi MRP'] as $name => $displayName) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $displayName, 'parent_id' => $parent->id],
            );
        }
    }
};

<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penyesuaian manual proyeksi arus kas (T3B-PR3, #1047).
 *
 * - Tabel `cash_flow_forecast_adjustments`: item inflow/outflow tambahan per skenario.
 *   `branch_id` null = penyesuaian company-wide; `company_id` mengikuti pola FX (default perusahaan 1).
 * - Izin leaf `cash_flow_forecast_report` (idempoten; tanpa parent).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_flow_forecast_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->string('scenario', 20)->default('base');
            $table->string('direction', 12);
            $table->string('category', 64);
            $table->date('expected_date');
            $table->char('currency', 3)->default('IDR');
            $table->decimal('amount', 15, 2);
            $table->string('description', 255);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['scenario', 'expected_date', 'is_active'], 'cffa_scenario_date_active_idx');
            $table->index(['branch_id', 'expected_date'], 'cffa_branch_date_idx');
        });

        Permission::query()->updateOrCreate(
            ['name' => 'cash_flow_forecast_report'],
            ['display_name' => 'Cash Flow Forecast Report', 'parent_id' => null],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_flow_forecast_adjustments');

        Permission::query()->where('name', 'cash_flow_forecast_report')->delete();
    }
};

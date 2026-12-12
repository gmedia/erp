<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manufaktur lanjutan (Track 6B, T6B-PR1, #1332): master Work Center, routing BOM, dan operasi routing.
 *
 * - `work_centers`: kapasitas & tarif per jam (desimal BCMath), unique `(company_id, code)`.
 * - `bom_routings`: routing per baris BOM dengan operasi berurutan, unique `(company_id, code)`.
 * - `bom_routing_operations`: operasi berurutan per routing, unique `(bom_routing_id, sequence)`.
 *
 * Semua FK domain memakai `restrictOnDelete()` (dijaga guard 422 saat dipakai); hanya operasi yang
 * dihapus bersama routing memakai `cascadeOnDelete()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_centers', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->decimal('capacity_hours_per_day', 6, 2)->default('8.00');
            $table->unsignedTinyInteger('working_days_per_week')->default(5);
            $table->decimal('efficiency_pct', 5, 2)->default('100.00');
            $table->decimal('setup_rate_per_hour', 18, 2)->default('0.00');
            $table->decimal('run_rate_per_hour', 18, 2)->default('0.00');
            $table->decimal('overhead_rate_per_hour', 18, 2)->default('0.00');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->index('branch_id');
            $table->index('is_active');
        });

        Schema::create('bom_routings', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('bill_of_material_id')->constrained('bill_of_materials')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 150);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->index('bill_of_material_id');
            $table->index('is_active');
        });

        Schema::create('bom_routing_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bom_routing_id')->constrained('bom_routings')->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->foreignId('work_center_id')->constrained('work_centers')->restrictOnDelete();
            $table->string('operation_name', 150);
            $table->decimal('setup_minutes', 10, 2)->default('0.00');
            $table->decimal('run_minutes_per_unit', 10, 4)->default('0.0000');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['bom_routing_id', 'sequence']);
            $table->index('work_center_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bom_routing_operations');
        Schema::dropIfExists('bom_routings');
        Schema::dropIfExists('work_centers');
    }
};

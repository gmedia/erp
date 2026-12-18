<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finite Capacity Scheduling / CRP (T9B-PR1, #1676).
 *
 * Menyimpan run simulasi/apply penjadwalan kapasitas terbatas per perusahaan dan segmen operasi
 * harian per work center. Segmen memungkinkan satu operasi panjang terpecah lintas hari kerja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_center_schedule_runs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('run_number', 60);
            $table->date('horizon_start_date');
            $table->date('horizon_end_date');
            $table->string('dispatch_rule', 24)->default('edd');
            $table->string('status', 24)->default('simulated');
            $table->json('summary_json')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'run_number'], 'wc_sched_runs_company_number_unique');
        });

        Schema::create('work_center_scheduled_operations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('schedule_run_id')->constrained('work_center_schedule_runs')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('work_center_id')->constrained('work_centers')->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->foreignId('bom_routing_operation_id')
                ->constrained('bom_routing_operations', 'id', 'wc_sched_ops_routing_op_fk')
                ->cascadeOnDelete();
            $table->unsignedInteger('operation_sequence');
            $table->unsignedInteger('segment_index')->default(1);
            $table->date('scheduled_date');
            $table->decimal('allocated_minutes', 12, 2);
            $table->decimal('work_center_daily_capacity_minutes', 12, 2);
            $table->decimal('daily_utilization_pct', 8, 2);
            $table->timestamps();

            $table->index(
                ['schedule_run_id', 'work_center_id', 'scheduled_date'],
                'wc_sched_ops_run_wc_date_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_center_scheduled_operations');
        Schema::dropIfExists('work_center_schedule_runs');
    }
};

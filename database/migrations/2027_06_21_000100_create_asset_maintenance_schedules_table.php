<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preventive maintenance schedule definitions (#2293).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('asset_maintenance_schedules')) {
            Schema::create('asset_maintenance_schedules', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
                $table->string('title', 255);
                $table->string('maintenance_type', 32)->default('preventive');
                $table->string('frequency', 32);
                $table->unsignedInteger('interval_days')->nullable();
                $table->date('next_due_date');
                $table->date('last_generated_for_date')->nullable();
                $table->decimal('estimated_cost', 18, 2)->nullable();
                $table->foreignId('assigned_to_employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['company_id', 'is_active', 'next_due_date'], 'ams_company_active_due_idx');
                $table->index('asset_id', 'ams_asset_idx');
                $table->index('branch_id', 'ams_branch_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_maintenance_schedules');
    }
};

<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lembur PP 35/2021 (T3A-PR3b, #1044):
 * - overtime_rate_configs: lapisan pengali per tipe hari, tier jam, dan rentang berlaku.
 * - overtime_requests: pengajuan lembur (ApprovalFlow, SoD, kunci payroll).
 * - Izin hr_overtime (create, edit, delete, approve) dan ess (leaf self-service).
 *
 * Idempoten untuk izin lewat updateOrCreate. down() menghapus tabel dan izin yang dibuat di sini.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'hr_overtime' => [
            'display_name' => 'Overtime',
            'children' => [
                'hr_overtime.create' => 'Create Overtime',
                'hr_overtime.edit' => 'Edit Overtime',
                'hr_overtime.delete' => 'Delete Overtime',
                'hr_overtime.approve' => 'Approve Overtime',
            ],
        ],
        'ess' => [
            'display_name' => 'Employee Self Service',
            'children' => [],
        ],
    ];

    public function up(): void
    {
        Schema::create('overtime_rate_configs', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('day_type', 20);
            $table->unsignedSmallInteger('hour_tier_from');
            $table->unsignedSmallInteger('hour_tier_to')->nullable();
            $table->decimal('multiplier', 6, 2);
            $table->unsignedSmallInteger('hourly_divisor')->default(173);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['day_type', 'effective_from', 'hour_tier_from'], 'ot_rate_day_eff_tier_uniq');
        });

        Schema::create('overtime_requests', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('request_number', 40)->unique();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->date('overtime_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->boolean('is_overnight')->default(false);
            $table->string('day_type', 20);
            $table->unsignedInteger('duration_minutes');
            $table->decimal('multiplier_hours', 8, 2);
            $table->unsignedSmallInteger('hourly_divisor_snapshot')->default(173);
            $table->text('reason');
            $table->string('status', 24);
            $table->boolean('is_locked_by_payroll')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'overtime_date']);
            $table->index(['employee_id', 'overtime_date']);
        });

        foreach (self::PERMISSIONS as $parentName => $definition) {
            $parent = Permission::query()->updateOrCreate(
                ['name' => $parentName],
                ['display_name' => $definition['display_name'], 'parent_id' => null],
            );

            foreach ($definition['children'] as $childName => $childDisplayName) {
                Permission::query()->updateOrCreate(
                    ['name' => $childName],
                    ['display_name' => $childDisplayName, 'parent_id' => $parent->id],
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_requests');
        Schema::dropIfExists('overtime_rate_configs');

        $childNames = [];

        foreach (self::PERMISSIONS as $definition) {
            $childNames = [...$childNames, ...array_keys($definition['children'])];
        }

        Permission::query()->whereIn('name', $childNames)->delete();

        foreach (array_keys(self::PERMISSIONS) as $parentName) {
            $parent = Permission::query()->where('name', $parentName)->first();

            if ($parent === null) {
                continue;
            }

            $hasRemainingChildren = Permission::query()->where('parent_id', $parent->id)->exists();

            if (! $hasRemainingChildren) {
                $parent->delete();
            }
        }
    }
};

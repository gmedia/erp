<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin HR & Payroll (T3A-PR1, #1035):
 * - `hr_attendance`, `hr_leave`, `hr_overtime`, `hr_payroll` (+ anak aksi)
 * - `ess` (Employee Self Service, leaf)
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk hanya bila tidak punya anak tersisa.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'hr_attendance' => [
            'display_name' => 'HR Attendance',
            'children' => [
                'hr_attendance.create' => 'Create HR Attendance',
                'hr_attendance.edit' => 'Edit HR Attendance',
                'hr_attendance.delete' => 'Delete HR Attendance',
                'hr_attendance.export' => 'Export HR Attendance',
            ],
        ],
        'hr_leave' => [
            'display_name' => 'HR Leave',
            'children' => [
                'hr_leave.create' => 'Create HR Leave',
                'hr_leave.edit' => 'Edit HR Leave',
                'hr_leave.delete' => 'Delete HR Leave',
                'hr_leave.approve' => 'Approve HR Leave',
            ],
        ],
        'hr_overtime' => [
            'display_name' => 'HR Overtime',
            'children' => [
                'hr_overtime.create' => 'Create HR Overtime',
                'hr_overtime.edit' => 'Edit HR Overtime',
                'hr_overtime.delete' => 'Delete HR Overtime',
                'hr_overtime.approve' => 'Approve HR Overtime',
            ],
        ],
        'hr_payroll' => [
            'display_name' => 'HR Payroll',
            'children' => [
                'hr_payroll.create' => 'Create HR Payroll',
                'hr_payroll.edit' => 'Edit HR Payroll',
                'hr_payroll.delete' => 'Delete HR Payroll',
                'hr_payroll.approve' => 'Approve HR Payroll',
                'hr_payroll.post' => 'Post HR Payroll',
                'hr_payroll.pay' => 'Pay HR Payroll',
                'hr_payroll.reverse' => 'Reverse HR Payroll',
                'hr_payroll.export' => 'Export HR Payroll',
                'hr_payroll.view_sensitive' => 'View Sensitive HR Payroll Data',
                'hr_payroll.export_coretax' => 'Export HR Payroll Coretax',
            ],
        ],
        'ess' => [
            'display_name' => 'Employee Self Service',
            'children' => [],
        ],
    ];

    public function up(): void
    {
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

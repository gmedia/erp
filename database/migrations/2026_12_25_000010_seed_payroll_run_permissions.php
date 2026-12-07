<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin granular payroll run (T3A-PR5a, #1055).
 *
 * `hr_payroll.create|edit|delete|approve|export|view_sensitive` sudah ada dari #1035; migrasi ini hanya
 * menambah aksi run yang belum ada. Idempoten (`updateOrCreate`). Induk `hr_payroll` tidak ditimpa.
 */
return new class extends Migration
{
    private const PARENT = 'hr_payroll';

    /**
     * @var array<string, string>
     */
    private const CHILDREN = [
        'hr_payroll.calculate' => 'Calculate HR Payroll Run',
        'hr_payroll.submit' => 'Submit HR Payroll Run',
        'hr_payroll.export_bank' => 'Export HR Payroll Bank Transfer',
    ];

    public function up(): void
    {
        $parent = Permission::query()->firstOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'HR Payroll', 'parent_id' => null],
        );

        foreach (self::CHILDREN as $name => $displayName) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $displayName, 'parent_id' => $parent->id],
            );
        }
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_keys(self::CHILDREN))->delete();
    }
};

<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin penilaian kinerja & KPI (T6D-PR3, #1393). Idempoten dan selaras dengan `PermissionSeeder`.
 * Tidak diberikan otomatis; admin memberikannya lewat halaman Permission.
 * `RoutePermissionCatalogTest` berjalan tanpa seeder, jadi izin wajib dibuat migrasi ini.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'performance' => [
            'display_name' => 'Performance Appraisal',
            'children' => [
                'performance.cycle.create' => 'Create Appraisal Cycle',
                'performance.cycle.edit' => 'Edit Appraisal Cycle',
                'performance.cycle.delete' => 'Delete Appraisal Cycle',
                'performance.appraisal.create' => 'Create Employee Appraisal',
                'performance.appraisal.edit' => 'Edit Employee Appraisal',
                'performance.appraisal.delete' => 'Delete Employee Appraisal',
                'performance.indicator.create' => 'Create KPI Indicator',
                'performance.indicator.edit' => 'Edit KPI Indicator',
                'performance.indicator.delete' => 'Delete KPI Indicator',
            ],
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
        foreach (array_keys(self::PERMISSIONS) as $parentName) {
            $parent = Permission::query()->where('name', $parentName)->first();

            if ($parent === null) {
                continue;
            }

            Permission::query()->where('parent_id', $parent->id)->delete();

            if (! Permission::query()->where('parent_id', $parent->id)->exists()) {
                $parent->delete();
            }
        }
    }
};

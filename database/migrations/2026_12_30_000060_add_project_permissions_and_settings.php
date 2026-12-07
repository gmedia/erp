<?php

use App\Models\Permission;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin granular & setting GL modul Proyek (T4C-PR1, #1073):
 * - `project` (+ create/edit/delete/bill/recognize_revenue) : proyek, WBS, anggota, milestone.
 * - `project_timesheet` (+ create/edit/delete/approve)       : timesheet proyek (fase berikutnya).
 * - `project_profitability_report`                           : laporan profitabilitas proyek (leaf).
 * - Empat setting akun GL proyek (nilai kosong) agar tampil di Admin Settings.
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * Backfill nilai setting dilakukan oleh CoaSeeder (hanya bila kosong).
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'project' => [
            'display_name' => 'Proyek',
            'children' => [
                'project.create' => 'Buat Proyek',
                'project.edit' => 'Ubah Proyek',
                'project.delete' => 'Hapus Proyek',
                'project.bill' => 'Tagih Proyek',
                'project.recognize_revenue' => 'Akui Pendapatan Proyek',
            ],
        ],
        'project_timesheet' => [
            'display_name' => 'Timesheet Proyek',
            'children' => [
                'project_timesheet.create' => 'Buat Timesheet Proyek',
                'project_timesheet.edit' => 'Ubah Timesheet Proyek',
                'project_timesheet.delete' => 'Hapus Timesheet Proyek',
                'project_timesheet.approve' => 'Setujui Timesheet Proyek',
            ],
        ],
        'project_profitability_report' => [
            'display_name' => 'Laporan Profitabilitas Proyek',
            'children' => [],
        ],
    ];

    /** @var list<string> */
    private const SETTING_KEYS = [
        'project_unbilled_revenue_account_id',
        'project_revenue_account_id',
        'project_direct_cost_account_id',
        'project_labor_absorption_account_id',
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

        foreach (self::SETTING_KEYS as $key) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                ['group' => 'accounting', 'value' => null, 'type' => 'string'],
            );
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

            if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
                $parent->delete();
            }
        }

        // Setting GL dibiarkan: bisa sudah diisi admin dan tidak aman dihapus otomatis.
    }
};

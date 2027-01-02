<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin Budget Control Phase 2 (#2357):
 * - `budget.revise`
 * - `budget.approve_revision`
 * - `budget.view_alerts`
 * - `budget.acknowledge_alert`
 *
 * Idempoten dan aditif. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman
 * Permission atau paket izin. `down()` menghapus anak tanpa menghapus induk `budget`.
 */
return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    private const CHILDREN = [
        'budget.revise' => 'Revise Budget',
        'budget.approve_revision' => 'Approve Budget Revision',
        'budget.view_alerts' => 'View Budget Alerts',
        'budget.acknowledge_alert' => 'Acknowledge Budget Alert',
    ];

    public function up(): void
    {
        $parent = Permission::query()->firstOrCreate(
            ['name' => 'budget'],
            ['display_name' => 'Budget', 'parent_id' => null],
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

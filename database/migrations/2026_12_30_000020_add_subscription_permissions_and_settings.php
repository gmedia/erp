<?php

use App\Models\Permission;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin dan setting GL langganan berulang (T4A-PR1, #1075):
 *
 * - `subscription` (+ create/edit/delete/manage_lifecycle/run_billing): langganan pelanggan.
 * - `subscription_plan` (+ create/edit/delete): master paket langganan.
 * - Setting `subscription_revenue_account_id` & `subscription_deferred_revenue_account_id`
 *   dibuat kosong; backfill dari COA 2026 Enhanced dilakukan migrasi berikutnya.
 *
 * Idempoten. Izin tidak diberikan otomatis ke siapa pun.
 */
return new class extends Migration
{
    /** @var array<string, array{display_name: string, children: array<string, string>}> */
    private const PERMISSIONS = [
        'subscription' => [
            'display_name' => 'Langganan Pelanggan',
            'children' => [
                'subscription.create' => 'Buat Langganan',
                'subscription.edit' => 'Ubah Langganan',
                'subscription.delete' => 'Hapus Langganan',
                'subscription.manage_lifecycle' => 'Kelola Siklus Langganan',
                'subscription.run_billing' => 'Jalankan Penagihan Langganan',
            ],
        ],
        'subscription_plan' => [
            'display_name' => 'Paket Langganan',
            'children' => [
                'subscription_plan.create' => 'Buat Paket Langganan',
                'subscription_plan.edit' => 'Ubah Paket Langganan',
                'subscription_plan.delete' => 'Hapus Paket Langganan',
            ],
        ],
    ];

    /** @var list<string> */
    private const SETTING_KEYS = [
        'subscription_revenue_account_id',
        'subscription_deferred_revenue_account_id',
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
        Setting::query()->whereIn('key', self::SETTING_KEYS)->delete();

        $childNames = [];

        foreach (self::PERMISSIONS as $definition) {
            $childNames = [...$childNames, ...array_keys($definition['children'])];
        }

        Permission::query()->whereIn('name', $childNames)->delete();
        Permission::query()->whereIn('name', array_keys(self::PERMISSIONS))->delete();
    }
};

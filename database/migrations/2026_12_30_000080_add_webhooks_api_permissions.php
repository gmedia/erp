<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin granular API key & webhook (T4E-PR1, #1088). Idempoten; tidak diberikan otomatis ke siapa pun.
 * Izin `webhook*` disiapkan di sini agar PR webhook berikutnya tidak perlu migrasi izin baru.
 */
return new class extends Migration
{
    /**
     * Parent => anak. Dipakai juga oleh down() agar penghapusan eksplisit per parent.
     *
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'api_key' => [
            'display_name' => 'API Key',
            'children' => [
                'api_key.create' => 'Buat API Key',
                'api_key.edit' => 'Ubah API Key',
                'api_key.delete' => 'Hapus API Key',
                'api_key.rotate' => 'Rotasi API Key',
                'api_key.revoke' => 'Cabut API Key',
            ],
        ],
        'webhook' => [
            'display_name' => 'Webhook',
            'children' => [
                'webhook.create' => 'Buat Webhook',
                'webhook.edit' => 'Ubah Webhook',
                'webhook.delete' => 'Hapus Webhook',
                'webhook.rotate' => 'Rotasi Secret Webhook',
                'webhook.replay' => 'Kirim Ulang Pengiriman Webhook',
                'webhook.test' => 'Uji Webhook',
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
    }
};

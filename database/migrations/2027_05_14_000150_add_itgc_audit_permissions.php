<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul paket bukti audit ITGC (T9C-PR5, #1686).
 *
 * Idempoten: `updateOrCreate` induk + tiga anak. `down()` menghapus anak dan
 * induk langsung via query delete tanpa membaca baris lebih dulu.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => 'itgc_audit'],
            ['display_name' => 'ITGC Audit Evidence Package', 'parent_id' => null],
        );

        foreach ([
            'itgc_audit.generate' => 'Generate ITGC Audit Evidence Package',
            'itgc_audit.export' => 'Export ITGC Audit Evidence Package',
            'itgc_audit.delete' => 'Delete ITGC Audit Evidence Package',
        ] as $name => $displayName) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $displayName, 'parent_id' => $parent->id],
            );
        }
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', [
            'itgc_audit.generate',
            'itgc_audit.export',
            'itgc_audit.delete',
        ])->delete();

        Permission::query()->where('name', 'itgc_audit')->delete();
    }
};

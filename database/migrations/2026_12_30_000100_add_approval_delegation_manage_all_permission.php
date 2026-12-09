<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin `approval_delegation.manage_all` (#1180): satu-satunya jalur (selain `view_all_companies`) untuk
 * mengatur delegasi atas nama approver lain. Idempoten; tidak diberikan otomatis ke siapa pun.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => 'approval_delegation'],
            ['display_name' => 'Approval Delegation', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'approval_delegation.manage_all'],
            ['display_name' => 'Kelola Semua Delegasi Persetujuan (Perusahaan Aktif)', 'parent_id' => $parent->id],
        );
    }

    public function down(): void
    {
        Permission::query()->where('name', 'approval_delegation.manage_all')->delete();
    }
};

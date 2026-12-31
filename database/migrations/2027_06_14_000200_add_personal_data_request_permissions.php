<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin permintaan data pribadi (#2263). Idempoten dan tidak diberikan otomatis ke siapa pun; admin memberikannya lewat
 * halaman Permission.
 */
return new class extends Migration
{
    private const PARENT = 'personal_data_request';

    /** @var array<string, string> */
    private const CHILDREN = [
        'personal_data_request.process' => 'Process Personal Data Requests',
        'personal_data_request.approve_deletion' => 'Approve and Execute Personal Data Deletion',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Personal Data Requests', 'parent_id' => null],
        );

        foreach (self::CHILDREN as $name => $displayName) {
            Permission::query()->updateOrCreate(['name' => $name], ['display_name' => $displayName, 'parent_id' => $parent->id]);
        }
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_keys(self::CHILDREN))->delete();
        Permission::query()->where('name', self::PARENT)->delete();
    }
};

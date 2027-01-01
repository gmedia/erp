<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin register insiden data pribadi (#2282). Idempoten dan tidak diberikan otomatis ke siapa pun; admin memberikannya
 * lewat halaman Permission.
 */
return new class extends Migration
{
    private const PARENT = 'personal_data_incident';

    /** @var array<string, string> */
    private const CHILDREN = [
        'personal_data_incident.create' => 'Manage Personal Data Incidents',
        'personal_data_incident.approve_close' => 'Approve Personal Data Incident Closure',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Personal Data Incidents', 'parent_id' => null],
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
        Permission::query()->where('name', self::PARENT)->delete();
    }
};

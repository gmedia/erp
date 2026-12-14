<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul biometrik (T6D-PR7, #1397). `biometric_device` (induk) dengan anak create|edit|delete, serta
 * `biometric_log` untuk melihat log punch. Idempoten (`updateOrCreate`) dan selaras dengan `PermissionSeeder`.
 */
return new class extends Migration
{
    private const PARENT = 'biometric_device';

    /**
     * @var array<string, string> permission => display name
     */
    private const CHILDREN = [
        'biometric_device.create' => 'Create Biometric Device',
        'biometric_device.edit' => 'Edit Biometric Device',
        'biometric_device.delete' => 'Delete Biometric Device',
        'biometric_log' => 'View Biometric Attendance Logs',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Biometric Device', 'parent_id' => null],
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

        $parent = Permission::query()->where('name', self::PARENT)->first();

        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }
    }
};

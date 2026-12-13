<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul recruitment HRM (T6D-PR1, #1391). Induk `recruitment` dan anak per entitas.
 * Idempoten (`updateOrCreate`) dan aditif: `down()` hanya menghapus izin yang dibuat migrasi ini
 * dan induknya bila tidak punya anak lain. Selaras dengan `PermissionSeeder`.
 */
return new class extends Migration
{
    private const PARENT = 'recruitment';

    /**
     * @var array<string, string> permission => display name
     */
    private const CHILDREN = [
        'recruitment.vacancy.create' => 'Create Recruitment Vacancy',
        'recruitment.vacancy.edit' => 'Edit Recruitment Vacancy',
        'recruitment.vacancy.delete' => 'Delete Recruitment Vacancy',
        'recruitment.applicant.create' => 'Create Recruitment Applicant',
        'recruitment.applicant.edit' => 'Edit Recruitment Applicant',
        'recruitment.applicant.delete' => 'Delete Recruitment Applicant',
        'recruitment.offer.create' => 'Create Recruitment Offer',
        'recruitment.offer.edit' => 'Edit Recruitment Offer',
        'recruitment.offer.delete' => 'Delete Recruitment Offer',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Recruitment', 'parent_id' => null],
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

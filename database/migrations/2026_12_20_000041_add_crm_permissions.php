<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin CRM (T2C-PR1, #994):
 * - `crm_lead` (+ create/edit/delete/convert)
 * - `crm_opportunity` (+ create/edit/delete/convert)
 * - `crm_activity` (+ create/edit/delete)
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk hanya bila tidak punya anak tersisa
 * (pengecekan parent_id, bukan whereDoesntHave).
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'crm_lead' => [
            'display_name' => 'CRM Lead',
            'children' => [
                'crm_lead.create' => 'Create CRM Lead',
                'crm_lead.edit' => 'Edit CRM Lead',
                'crm_lead.delete' => 'Delete CRM Lead',
                'crm_lead.convert' => 'Convert CRM Lead',
            ],
        ],
        'crm_opportunity' => [
            'display_name' => 'CRM Opportunity',
            'children' => [
                'crm_opportunity.create' => 'Create CRM Opportunity',
                'crm_opportunity.edit' => 'Edit CRM Opportunity',
                'crm_opportunity.delete' => 'Delete CRM Opportunity',
                'crm_opportunity.convert' => 'Convert CRM Opportunity',
            ],
        ],
        'crm_activity' => [
            'display_name' => 'CRM Activity',
            'children' => [
                'crm_activity.create' => 'Create CRM Activity',
                'crm_activity.edit' => 'Edit CRM Activity',
                'crm_activity.delete' => 'Delete CRM Activity',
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

            if ($parent === null) {
                continue;
            }

            $hasRemainingChildren = Permission::query()->where('parent_id', $parent->id)->exists();

            if (! $hasRemainingChildren) {
                $parent->delete();
            }
        }
    }
};

<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Izin 3-way match posting gate (T8A-PR2, #1640) dan pelebaran status tagihan:
 * - `supplier_bills.status` menjadi string(40) agar status non-payable `pending_match_approval` valid.
 * - `supplier_bill.approve_match_variance` (di bawah induk `supplier_bill`)
 * - `three_way_match_policy` (+ `three_way_match_policy.manage`)
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk hanya bila tidak punya anak tersisa.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const LEGACY_STATUSES = [
        'draft',
        'confirmed',
        'partially_paid',
        'paid',
        'overdue',
        'cancelled',
        'void',
    ];

    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'supplier_bill' => [
            'display_name' => 'Supplier Bill',
            'children' => [
                'supplier_bill.approve_match_variance' => 'Approve Supplier Bill Match Variance',
            ],
        ],
        'three_way_match_policy' => [
            'display_name' => 'Three-Way Match Policy',
            'children' => [
                'three_way_match_policy.manage' => 'Manage Three-Way Match Policy',
            ],
        ],
    ];

    public function up(): void
    {
        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->string('status', 40)->default('draft')->change();
        });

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
        DB::table('supplier_bills')
            ->where('status', 'pending_match_approval')
            ->update(['status' => 'draft', 'amount_due' => '0.00']);

        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->enum('status', self::LEGACY_STATUSES)->default('draft')->change();
        });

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

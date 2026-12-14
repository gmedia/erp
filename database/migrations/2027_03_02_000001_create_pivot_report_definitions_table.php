<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Definisi laporan pivot BI ad-hoc (T6A-PR8, #1420).
 *
 * Konfigurasi disimpan sebagai JSON berisi kunci whitelist dari PivotDatasetRegistry (bukan SQL).
 * FK `company_id` memakai restrictOnDelete: perusahaan yang masih punya definisi tidak boleh terhapus.
 *
 * Izin dibuat di migrasi (idempoten) karena RoutePermissionCatalogTest berjalan tanpa seeder.
 */
return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    private const CHILDREN = [
        'pivot_report.create' => 'Create Pivot Report',
        'pivot_report.edit' => 'Edit Pivot Report',
        'pivot_report.delete' => 'Delete Pivot Report',
        'pivot_report.run' => 'Run Pivot Report',
    ];

    private const PARENT = 'pivot_report';

    public function up(): void
    {
        Schema::create('pivot_report_definitions', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('dataset', 60);
            $table->json('config');
            $table->boolean('is_shared')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'name'], 'pivot_report_definitions_company_name_unique');
            $table->index(['company_id', 'dataset'], 'pivot_report_definitions_company_dataset_index');
        });

        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Pivot Report', 'parent_id' => null],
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
        Schema::dropIfExists('pivot_report_definitions');

        Permission::query()->whereIn('name', array_keys(self::CHILDREN))->delete();

        $parent = Permission::query()->where('name', self::PARENT)->first();

        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }
    }
};

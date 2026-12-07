<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Komponen gaji (T3A-PR4, #1037).
 *
 * Murni aditif. `type` dan `calculation_type` divalidasi di FormRequest/Action,
 * bukan enum DB, supaya penambahan kategori tidak memerlukan migrasi ulang.
 * Juga mendaftarkan izin route payroll `hr_payroll` & `hr_payroll.edit` (idempoten).
 */
return new class extends Migration
{
    private const PARENT_PERMISSION = 'hr_payroll';

    private const EDIT_PERMISSION = 'hr_payroll.edit';

    public function up(): void
    {
        Schema::create('payroll_components', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('type', 20);
            $table->boolean('is_taxable')->default(true);
            $table->boolean('is_bpjs_kesehatan_base')->default(false);
            $table->boolean('is_bpjs_ketenagakerjaan_base')->default(false);
            $table->boolean('is_fixed_allowance')->default(false);
            $table->string('calculation_type', 20);
            $table->foreignId('gl_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'is_active']);
        });

        Schema::create('employee_salary_components', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('payroll_component_id')->constrained('payroll_components')->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'payroll_component_id', 'effective_from'], 'esc_employee_component_effective_uniq');
        });

        $this->seedPermissions();
    }

    public function down(): void
    {
        $this->removePermissionsIfUnused();

        Schema::dropIfExists('employee_salary_components');
        Schema::dropIfExists('payroll_components');
    }

    /**
     * Izin route payroll (`hr_payroll` baca, `hr_payroll.edit` tulis). Idempoten: `updateOrCreate`
     * per nama, sehingga aman bila PermissionSeeder atau migrasi lain sudah membuatnya.
     */
    private function seedPermissions(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT_PERMISSION],
            ['display_name' => 'HR Payroll', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => self::EDIT_PERMISSION],
            ['display_name' => 'Edit HR Payroll', 'parent_id' => $parent->id],
        );
    }

    /**
     * Hapus izin payroll hanya bila tidak sedang dipakai karyawan (pivot) atau izin lain sebagai parent.
     */
    private function removePermissionsIfUnused(): void
    {
        $child = Permission::query()->where('name', self::EDIT_PERMISSION)->first();
        $parent = Permission::query()->where('name', self::PARENT_PERMISSION)->first();

        if ($child !== null && ! DB::table('employee_permission')->where('permission_id', $child->id)->exists()) {
            $child->delete();
        }

        if ($parent !== null
            && ! DB::table('employee_permission')->where('permission_id', $parent->id)->exists()
            && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }
    }
};

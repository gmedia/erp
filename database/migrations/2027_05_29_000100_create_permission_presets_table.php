<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paket izin siap pakai (#2039).
 *
 * Aditif: paket hanya cetakan. Izin yang berlaku tetap dibaca dari `employee_permission`, jadi mengubah atau menghapus
 * paket tidak mengubah izin karyawan yang sudah pernah menerimanya.
 *
 * MariaDB menganggap NULL selalu berbeda di indeks unik, jadi paket bawaan memakai kunci 0 lewat kolom generated
 * `company_scope_key` (pola #1970). Paket yang perusahaannya sudah dihapus berkunci NULL: tidak dipakai siapa pun, dan
 * tidak boleh bentrok dengan paket bawaan sehingga menggagalkan penghapusan perusahaan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permission_presets', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            // @allow-null-on-delete: paket hanya cetakan izin, tidak boleh menahan penghapusan perusahaan
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->boolean('is_system')->default(false);
            $table->unsignedBigInteger('company_scope_key')->nullable()->virtualAs('COALESCE(company_id, IF(is_system, 0, NULL))');
            $table->timestamps();

            $table->unique(['company_scope_key', 'code'], 'permission_presets_scope_code_unique');
        });

        Schema::create('permission_preset_permission', function (Blueprint $table): void {
            $table->foreignId('permission_preset_id')->constrained('permission_presets')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();

            $table->primary(['permission_preset_id', 'permission_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_preset_permission');
        Schema::dropIfExists('permission_presets');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Profil HR karyawan (T3A-PR1, #1035).
 *
 * - `employee_hr_profiles`: PTKP, status pajak/BPJS, rekening, dan PII terenkripsi
 *   (NIK, NPWP, nomor BPJS, nomor rekening). Setiap PII menyimpan 3 bentuk:
 *   ciphertext (`*_encrypted`), 4 digit terakhir untuk tampilan (`*_last4`), dan
 *   blind index HMAC (`*_hash`) untuk cek duplikasi tanpa membuka plaintext.
 * - `employments`: atasan langsung (`manager_employee_id`) dan jenis kontrak (`employment_type`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_hr_profiles', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('employee_id')->unique()->constrained('employees')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies');

            $table->string('ptkp_status', 10)->default('TK/0');
            $table->string('marital_status', 20)->default('single');
            $table->unsignedTinyInteger('dependents_count')->default(0);
            $table->string('tax_calculation_method', 20)->default('gross');
            $table->string('jkk_risk_group', 20)->default('low');
            $table->boolean('is_bpjs_kesehatan_enrolled')->default(true);
            $table->boolean('is_bpjs_ketenagakerjaan_enrolled')->default(true);

            $table->string('bank_name', 100)->nullable();
            $table->string('bank_branch', 100)->nullable();
            $table->string('bank_account_holder', 150)->nullable();

            // PII terenkripsi (UU PDP). Plaintext tidak pernah disimpan.
            $table->text('nik_encrypted')->nullable();
            $table->text('npwp_16_encrypted')->nullable();
            $table->text('bpjs_kesehatan_no_encrypted')->nullable();
            $table->text('bpjs_ketenagakerjaan_no_encrypted')->nullable();
            $table->text('bank_account_number_encrypted')->nullable();

            // 4 digit terakhir untuk tampilan masked.
            $table->string('nik_last4', 4)->nullable();
            $table->string('npwp_16_last4', 4)->nullable();
            $table->string('bpjs_kesehatan_no_last4', 4)->nullable();
            $table->string('bpjs_ketenagakerjaan_no_last4', 4)->nullable();
            $table->string('bank_account_number_last4', 4)->nullable();

            // Blind index HMAC untuk pengecekan duplikasi.
            $table->string('nik_hash', 64)->nullable()->index();
            $table->string('npwp_16_hash', 64)->nullable()->index();
            $table->string('bpjs_kesehatan_no_hash', 64)->nullable()->index();
            $table->string('bpjs_ketenagakerjaan_no_hash', 64)->nullable()->index();
            $table->string('bank_account_number_hash', 64)->nullable()->index();

            $table->timestamps();
        });

        Schema::table('employments', function (Blueprint $table) {
            $table->foreignId('manager_employee_id')->nullable()->after('branch_id')
                ->constrained('employees')->nullOnDelete();
            $table->string('employment_type', 20)->nullable()->after('employment_status');
        });

        // Prasyarat ESS 1:1: satu user hanya terhubung ke satu karyawan. NULL tetap diizinkan (MySQL/MariaDB
        // mengizinkan banyak NULL pada unique index).
        Schema::table('employees', function (Blueprint $table) {
            $table->unique('user_id', 'employees_user_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('employees_user_id_unique');
        });

        Schema::table('employments', function (Blueprint $table) {
            $table->dropForeign(['manager_employee_id']);
            $table->dropColumn(['manager_employee_id', 'employment_type']);
        });

        Schema::dropIfExists('employee_hr_profiles');
    }
};

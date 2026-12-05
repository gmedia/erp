<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identitas pajak aditif pada master pelanggan, pemasok, dan cabang (#958, T1A-PR1).
 * Semua kolom nullable agar data v1.4.0 tetap valid; validasi panjang digit ada di Form Request.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const PARTY_COLUMNS = [
        'npwp_16',
        'nik',
        'nitku_22',
        'is_pkp',
        'pkp_number',
        'pkp_registered_at',
        'tax_address',
    ];

    /** @var list<string> */
    private const BRANCH_COLUMNS = [
        'npwp_16',
        'nitku_22',
        'is_pkp',
        'tax_office_code',
        'tax_address',
    ];

    public function up(): void
    {
        foreach (['customers', 'suppliers'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->string('npwp_16', 16)->nullable();
                $blueprint->string('nik', 16)->nullable();
                $blueprint->string('nitku_22', 22)->nullable();
                $blueprint->boolean('is_pkp')->default(false);
                $blueprint->string('pkp_number', 64)->nullable();
                $blueprint->date('pkp_registered_at')->nullable();
                $blueprint->text('tax_address')->nullable();
            });
        }

        Schema::table('branches', function (Blueprint $blueprint): void {
            $blueprint->string('npwp_16', 16)->nullable();
            $blueprint->string('nitku_22', 22)->nullable();
            $blueprint->boolean('is_pkp')->default(false);
            $blueprint->string('tax_office_code', 16)->nullable();
            $blueprint->text('tax_address')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['customers', 'suppliers'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn(self::PARTY_COLUMNS);
            });
        }

        Schema::table('branches', function (Blueprint $blueprint): void {
            $blueprint->dropColumn(self::BRANCH_COLUMNS);
        });
    }
};

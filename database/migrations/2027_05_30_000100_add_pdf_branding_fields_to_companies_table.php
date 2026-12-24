<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kontak dan penanda tangan per perusahaan untuk kop dan kotak tanda tangan PDF (#2074).
 *
 * Aditif dan aman diulang: semua kolom nullable, dan setiap kolom diperiksa sendiri supaya migrasi yang terhenti di
 * tengah bisa dilanjutkan.
 */
return new class extends Migration
{
    /** Nama kolom => panjang maksimum; null berarti kolom teks. */
    private const COLUMNS = [
        'address' => null,
        'phone' => 50,
        'email' => 255,
        'website' => 255,
        'pdf_signer_name' => 255,
        'pdf_signer_title' => 255,
        'pdf_signature_path' => 255,
    ];

    public function up(): void
    {
        $missing = array_filter(
            self::COLUMNS,
            fn (string $column): bool => ! Schema::hasColumn('companies', $column),
            ARRAY_FILTER_USE_KEY,
        );

        if ($missing === []) {
            return;
        }

        Schema::table('companies', function (Blueprint $table) use ($missing): void {
            foreach ($missing as $column => $length) {
                $definition = $length === null ? $table->text($column) : $table->string($column, $length);
                $definition->nullable();
            }
        });
    }

    public function down(): void
    {
        $existing = array_values(array_filter(
            array_keys(self::COLUMNS),
            fn (string $column): bool => Schema::hasColumn('companies', $column),
        ));

        if ($existing === []) {
            return;
        }

        Schema::table('companies', function (Blueprint $table) use ($existing): void {
            $table->dropColumn($existing);
        });
    }
};

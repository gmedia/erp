<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lampiran pendukung jurnal dan faktur pelanggan (#2075), pola kolom sama dengan `supplier_bills`.
 *
 * Aman diulang: kolom yang sudah ada (atau sudah hilang saat rollback) dilewati.
 */
return new class extends Migration
{
    /** Tabel => kolom yang mendahului kolom lampiran. */
    private const TABLES = [
        'journal_entries' => 'description',
        'customer_invoices' => 'notes',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName => $previousColumn) {
            foreach (['attachment_path' => $previousColumn, 'attachment_original_name' => 'attachment_path'] as $column => $after) {
                if (! Schema::hasColumn($tableName, $column)) {
                    Schema::table($tableName, function (Blueprint $table) use ($column, $after): void {
                        $table->string($column)->nullable()->after($after);
                    });
                }
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $tableName) {
            foreach (['attachment_original_name', 'attachment_path'] as $column) {
                if (Schema::hasColumn($tableName, $column)) {
                    Schema::table($tableName, function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }
    }
};

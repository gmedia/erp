<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kode dan email data master cukup unik di dalam satu perusahaan (#1947).
 *
 * MariaDB menganggap NULL selalu berbeda di indeks unik, jadi baris tanpa perusahaan memakai kunci 0 lewat kolom
 * generated `company_scope_key` (pola `document_sequences`). Kolom nilai ditaruh di depan supaya pencarian lewat kode
 * atau email tanpa perusahaan tetap memakai indeks ini. Larangan kode produk bersama dipakai lagi oleh perusahaan mana
 * pun tidak bisa dijaga indeks; itu dijaga AbstractProductRequest.
 *
 * Rollback ditolak sebelum mengubah apa pun bila dua perusahaan sudah memakai nilai yang sama.
 */
return new class extends Migration
{
    private const SCOPE_KEY = 'company_scope_key';

    /** @var array<string, list<string>> */
    private const UNIQUE_COLUMNS = [
        'products' => ['code'],
        'assets' => ['asset_code', 'barcode'],
        'customers' => ['email'],
        'suppliers' => ['email'],
        'tax_groups' => ['code'],
    ];

    public function up(): void
    {
        foreach (self::UNIQUE_COLUMNS as $table => $columns) {
            if (! Schema::hasColumn($table, self::SCOPE_KEY)) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->unsignedBigInteger(self::SCOPE_KEY)->virtualAs('COALESCE(company_id, 0)');
                });
            }

            foreach ($columns as $column) {
                $this->addUnique($table, [$column, self::SCOPE_KEY], $this->companyIndex($table, $column));
                $this->dropUnique($table, $this->globalIndex($table, $column));
            }
        }
    }

    public function down(): void
    {
        $this->assertNoSharedValues();

        foreach (self::UNIQUE_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->addUnique($table, [$column], $this->globalIndex($table, $column));
                $this->dropUnique($table, $this->companyIndex($table, $column));
            }

            if (Schema::hasColumn($table, self::SCOPE_KEY)) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropColumn(self::SCOPE_KEY);
                });
            }
        }
    }

    private function globalIndex(string $table, string $column): string
    {
        return "{$table}_{$column}_unique";
    }

    private function companyIndex(string $table, string $column): string
    {
        return "{$table}_company_{$column}_unique";
    }

    /**
     * @param  list<string>  $columns
     */
    private function addUnique(string $table, array $columns, string $index): void
    {
        if (Schema::hasIndex($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $index): void {
            $blueprint->unique($columns, $index);
        });
    }

    private function dropUnique(string $table, string $index): void
    {
        if (! Schema::hasIndex($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
            $blueprint->dropUnique($index);
        });
    }

    private function assertNoSharedValues(): void
    {
        foreach (self::UNIQUE_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $isShared = DB::table($table)
                    ->select($column)
                    ->whereNotNull($column)
                    ->groupBy($column)
                    ->havingRaw('COUNT(*) > 1')
                    ->exists();

                if ($isShared) {
                    throw new RuntimeException("Rollback dibatalkan: {$table}.{$column} sudah dipakai lebih dari satu perusahaan.");
                }
            }
        }
    }
};

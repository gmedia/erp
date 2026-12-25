<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nilai dasar (mata uang fungsional) pemakaian uang muka pelanggan (#2104): bagian bersih 21320 dan PPN pada kurs uang muka,
 * kredit piutang pada kurs historis faktur, serta selisihnya yang menyesuaikan pendapatan. Hanya ditulis server.
 * Aman diulang: kolom yang sudah ada (atau sudah hilang saat rollback) dilewati.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const COLUMNS = [
        'net_base_amount',
        'tax_base_amount',
        'ar_base_amount',
        'revenue_adjustment_base',
    ];

    public function up(): void
    {
        $missing = array_values(array_filter(
            self::COLUMNS,
            fn (string $column): bool => ! Schema::hasColumn('customer_down_payment_allocations', $column),
        ));

        if ($missing !== []) {
            Schema::table('customer_down_payment_allocations', function (Blueprint $table) use ($missing): void {
                $after = 'tax_amount';
                foreach ($missing as $column) {
                    $table->decimal($column, 18, 2)->nullable()->after($after);
                    $after = $column;
                }
            });
        }

        DB::table('customer_down_payment_allocations')
            ->whereNull('net_base_amount')
            ->update([
                'net_base_amount' => DB::raw('net_amount'),
                'tax_base_amount' => DB::raw('tax_amount'),
                'ar_base_amount' => DB::raw('amount'),
                'revenue_adjustment_base' => 0,
            ]);
    }

    public function down(): void
    {
        $existing = array_values(array_filter(
            self::COLUMNS,
            fn (string $column): bool => Schema::hasColumn('customer_down_payment_allocations', $column),
        ));

        if ($existing === []) {
            return;
        }

        Schema::table('customer_down_payment_allocations', function (Blueprint $table) use ($existing): void {
            $table->dropColumn($existing);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Aset yang dibuat lewat API atau impor dulu tersimpan dengan nilai buku 0 (nilai bawaan kolom), sehingga selalu dilewati
 * saat penyusutan dihitung (#1950). Aset yang belum pernah disusutkan bernilai buku sebesar harga perolehannya. Aset yang
 * dilepas, hilang, atau terhapus ikut diisi karena statusnya bisa dikembalikan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('assets')
            ->whereRaw('COALESCE(book_value, 0) = 0')
            ->whereRaw('COALESCE(accumulated_depreciation, 0) = 0')
            ->where('purchase_cost', '>', 0)
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('asset_depreciation_lines as details')
                    ->join('asset_depreciation_runs as runs', 'runs.id', '=', 'details.asset_depreciation_run_id')
                    ->whereColumn('details.asset_id', 'assets.id')
                    ->where('runs.status', 'posted');
            })
            ->update(['book_value' => DB::raw('purchase_cost')]);
    }

    public function down(): void
    {
        // Intentionally empty. Nilai buku 0 adalah data yang salah dan tidak perlu dikembalikan.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Run penyusutan aset per perusahaan (#1942). Kunci unik periode ikut memuat `company_id` supaya dua perusahaan bisa
 * menghitung bulan yang sama; tahun buku tetap dipakai bersama.
 *
 * Run lama yang sudah punya jurnal mengikuti perusahaan jurnalnya, selain itu mengikuti perusahaan asetnya. Run yang
 * belum dicatat dan berisi aset beberapa perusahaan dibatalkan supaya bisa dihitung ulang per perusahaan.
 *
 * Rollback ditolak database, sebelum mengubah apa pun, bila dua perusahaan sudah punya run untuk periode yang sama.
 */
return new class extends Migration
{
    private const TABLE = 'asset_depreciation_runs';

    private const OLD_UNIQUE = 'asset_depr_runs_period_unique';

    private const NEW_UNIQUE = 'asset_depr_runs_company_period_unique';

    private const STATUS_INDEX = 'asset_depr_runs_company_status_idx';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'company_id')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('companies')->restrictOnDelete();
            });
        }

        $this->backfill();

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id')->nullable(false)->change();
        });

        $this->replaceUnique();
    }

    public function down(): void
    {
        if (! Schema::hasIndex(self::TABLE, self::OLD_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unique(['fiscal_year_id', 'period_start', 'period_end'], self::OLD_UNIQUE);
            });
        }

        if (! Schema::hasColumn(self::TABLE, 'company_id')) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropForeign(['company_id']);
        });

        foreach ([self::NEW_UNIQUE, self::STATUS_INDEX] as $index) {
            if (Schema::hasIndex(self::TABLE, $index)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index);
                });
            }
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropColumn('company_id');
        });
    }

    private function backfill(): void
    {
        $defaultCompanyId = (int) DB::table('companies')->orderByDesc('is_default')->orderBy('id')->value('id');
        $assetOwner = 'COALESCE(assets.company_id, branches.company_id, ?)';

        $runs = DB::table(self::TABLE . ' as runs')
            ->leftJoin('journal_entries as journals', 'journals.id', '=', 'runs.journal_entry_id')
            ->leftJoin('asset_depreciation_lines as details', 'details.asset_depreciation_run_id', '=', 'runs.id')
            ->leftJoin('assets', 'assets.id', '=', 'details.asset_id')
            ->leftJoin('branches', 'branches.id', '=', 'assets.branch_id')
            ->whereNull('runs.company_id')
            ->groupBy('runs.id', 'runs.status', 'journals.id', 'journals.company_id')
            ->select('runs.id', 'runs.status', 'journals.id as journal_id', 'journals.company_id as journal_company_id')
            ->selectRaw("MIN({$assetOwner}) as asset_company_id", [$defaultCompanyId])
            ->selectRaw("COUNT(DISTINCT {$assetOwner}) as asset_company_count", [$defaultCompanyId])
            ->get();

        foreach ($runs as $run) {
            $isPosted = $run->journal_id !== null || $run->status === 'posted';

            DB::table(self::TABLE)->where('id', $run->id)->update([
                'company_id' => $run->journal_id !== null
                    ? $run->journal_company_id ?? $defaultCompanyId
                    : $run->asset_company_id,
                'status' => ! $isPosted && $run->asset_company_count > 1 ? 'void' : $run->status,
            ]);
        }
    }

    private function replaceUnique(): void
    {
        // FK fiscal_year_id bisa ditopang unique lama; pastikan ada indeks tersendiri sebelum unique lama dilepas.
        if (! Schema::hasIndex(self::TABLE, ['fiscal_year_id'])) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->index('fiscal_year_id', 'asset_depreciation_runs_fiscal_year_id_index');
            });
        }

        if (! Schema::hasIndex(self::TABLE, self::NEW_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unique(['company_id', 'fiscal_year_id', 'period_start', 'period_end'], self::NEW_UNIQUE);
            });
        }

        // Tanpa indeks ini, pengecekan run yang belum dicatat ikut mengunci run perusahaan lain.
        if (! Schema::hasIndex(self::TABLE, self::STATUS_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->index(['company_id', 'status'], self::STATUS_INDEX);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::OLD_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropUnique(self::OLD_UNIQUE);
            });
        }
    }
};

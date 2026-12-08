<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `company_id` pada template jurnal berulang (T4D-PR3b, #1121) agar daftar/eksekusi template terisolasi
 * per perusahaan. Nullable + FK `nullOnDelete()`; baris lama diisi perusahaan default (selaras backfill
 * T4D-PR2). Idempoten: kolom dan indeks yang sudah ada dilewati.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('recurring_journals', 'company_id')) {
            Schema::table('recurring_journals', function (Blueprint $table): void {
                $table->unsignedBigInteger('company_id')->nullable()->after('id');
                $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
            });
        }

        if (! Schema::hasIndex('recurring_journals', ['company_id', 'next_run_date'])) {
            Schema::table('recurring_journals', function (Blueprint $table): void {
                $table->index(['company_id', 'next_run_date']);
            });
        }

        $defaultCompanyId = DB::table('companies')->orderByDesc('is_default')->orderBy('id')->value('id');

        if ($defaultCompanyId !== null) {
            DB::table('recurring_journals')->whereNull('company_id')->update(['company_id' => $defaultCompanyId]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('recurring_journals', 'company_id')) {
            return;
        }

        Schema::table('recurring_journals', function (Blueprint $table): void {
            $table->dropForeign(['company_id']);
        });

        if (Schema::hasIndex('recurring_journals', ['company_id', 'next_run_date'])) {
            Schema::table('recurring_journals', function (Blueprint $table): void {
                $table->dropIndex(['company_id', 'next_run_date']);
            });
        }

        Schema::table('recurring_journals', function (Blueprint $table): void {
            $table->dropColumn('company_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penandaan biaya proyek (T4C-PR3a, #1105): `project_id` + `project_task_id` (nullable, FK restrictOnDelete: jejak audit GL terposting tidak boleh kehilangan atribusi)
 * pada baris klaim beban, item tagihan pemasok, dan baris jurnal; serta penanda penyerapan tenaga kerja
 * pada `project_timesheets` (anti double-posting atomik: kolom unik per jurnal).
 *
 * Aditif dan idempoten (cek `hasColumn`). Kolom lama tidak diubah, sehingga dokumen tanpa tag tetap sama.
 * `down()` aman untuk InnoDB: FK dilepas lebih dulu, lalu indeks, baru kolom.
 */
return new class extends Migration
{
    /**
     * @var array<string, string> tabel => nama indeks komposit
     */
    private const TAGGED_TABLES = [
        'expense_claim_lines' => 'ecl_project_task_idx',
        'supplier_bill_items' => 'sbi_project_task_idx',
        'journal_entry_lines' => 'jel_project_task_idx',
    ];

    public function up(): void
    {
        foreach (self::TAGGED_TABLES as $tableName => $indexName) {
            if (Schema::hasColumn($tableName, 'project_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
                $table->foreignId('project_id')->nullable()->constrained('projects')->restrictOnDelete();
                $table->foreignId('project_task_id')->nullable()->constrained('project_tasks')->restrictOnDelete();
                $table->index(['project_id', 'project_task_id'], $indexName);
            });
        }

        if (! Schema::hasColumn('project_timesheets', 'labor_absorption_journal_entry_id')) {
            Schema::table('project_timesheets', function (Blueprint $table): void {
                $table->foreignId('labor_absorption_journal_entry_id')->nullable()->constrained('journal_entries', 'id', 'pt_labor_je_fk')->restrictOnDelete();
                $table->dateTime('labor_absorbed_at')->nullable();
                $table->unique('labor_absorption_journal_entry_id', 'project_timesheets_labor_je_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('project_timesheets', 'labor_absorption_journal_entry_id')) {
            Schema::table('project_timesheets', function (Blueprint $table): void {
                $table->dropForeign('pt_labor_je_fk');
            });

            Schema::table('project_timesheets', function (Blueprint $table): void {
                $table->dropUnique('project_timesheets_labor_je_unique');
                $table->dropColumn(['labor_absorption_journal_entry_id', 'labor_absorbed_at']);
            });
        }

        foreach (self::TAGGED_TABLES as $tableName => $indexName) {
            if (! Schema::hasColumn($tableName, 'project_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropForeign(['project_id']);
                $table->dropForeign(['project_task_id']);
            });

            Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
                $table->dropIndex($indexName);
                $table->dropColumn(['project_id', 'project_task_id']);
            });
        }
    }
};

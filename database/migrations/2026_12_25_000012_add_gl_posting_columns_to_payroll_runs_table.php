<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom jurnal GL, pembayaran, dan pembalikan pada payroll_runs (T3A-PR5b, #1061).
 *
 * Izin granular `hr_payroll.post|pay|reverse` sudah ada dari #1035 (migrasi 000002 dan PermissionSeeder),
 * sehingga tidak ada izin baru. Seluruh timestamp memakai `dateTime` (bukan `timestamp`, hindari batas Y2038).
 * FK jurnal/akun memakai `restrictOnDelete` agar jurnal dan akun bank yang sudah dipakai tidak bisa dihapus.
 *
 * Unik cabang+periode+jenis diganti kolom `active_slot_key` (dikelola model `PayrollRun::saving`): terisi
 * hanya untuk run aktif dan NULL untuk run `cancelled`/`reversed`. Run pengganti pasca-reversal/cancel
 * dapat dibuat, sedangkan dua run aktif pada slot yang sama tetap ditolak oleh unique index (aman
 * MariaDB dan SQLite, NULL berulang diizinkan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table): void {
            $table->foreignId('journal_entry_id')->nullable()->after('approved_at')
                ->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('payment_journal_entry_id')->nullable()->after('journal_entry_id')
                ->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->after('payment_journal_entry_id')
                ->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('payment_reversal_journal_entry_id')->nullable()->after('reversal_journal_entry_id')
                ->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('payment_bank_account_id')->nullable()->after('payment_reversal_journal_entry_id')
                ->constrained('accounts')->restrictOnDelete();
            $table->dateTime('posted_at')->nullable()->after('payment_bank_account_id');
            $table->foreignId('posted_by')->nullable()->after('posted_at')->constrained('users')->nullOnDelete();
            $table->dateTime('paid_at')->nullable()->after('posted_by');
            $table->foreignId('paid_by')->nullable()->after('paid_at')->constrained('users')->nullOnDelete();
            $table->dateTime('reversed_at')->nullable()->after('paid_by');
            $table->foreignId('reversed_by')->nullable()->after('reversed_at')->constrained('users')->nullOnDelete();
            $table->text('reversal_reason')->nullable()->after('reversed_by');
            $table->string('active_slot_key', 64)->nullable()->after('reversal_reason');
        });

        // FK branch_id tadinya bersandar pada unique komposit; sediakan indeks pengganti sebelum unique dilepas.
        Schema::table('payroll_runs', function (Blueprint $table): void {
            $table->index(['branch_id', 'period_year', 'period_month', 'run_type'], 'payroll_runs_period_lookup_index');
        });

        DB::table('payroll_runs')->orderBy('id')->each(function (object $row): void {
            if (in_array($row->status, ['cancelled', 'reversed'], true)) {
                return;
            }

            DB::table('payroll_runs')->where('id', $row->id)->update([
                'active_slot_key' => sprintf('%d:%d:%d:%s', $row->branch_id, $row->period_year, $row->period_month, $row->run_type),
            ]);
        });

        Schema::table('payroll_runs', function (Blueprint $table): void {
            $table->dropUnique('payroll_runs_period_unique');
            $table->unique('active_slot_key', 'payroll_runs_active_slot_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table): void {
            $table->dropUnique('payroll_runs_active_slot_unique');
            $table->unique(['branch_id', 'period_year', 'period_month', 'run_type'], 'payroll_runs_period_unique');
            $table->dropIndex('payroll_runs_period_lookup_index');
            $table->dropColumn('active_slot_key');
        });

        Schema::table('payroll_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('journal_entry_id');
            $table->dropConstrainedForeignId('payment_journal_entry_id');
            $table->dropConstrainedForeignId('reversal_journal_entry_id');
            $table->dropConstrainedForeignId('payment_reversal_journal_entry_id');
            $table->dropConstrainedForeignId('payment_bank_account_id');
            $table->dropConstrainedForeignId('posted_by');
            $table->dropConstrainedForeignId('paid_by');
            $table->dropConstrainedForeignId('reversed_by');
            $table->dropColumn(['posted_at', 'paid_at', 'reversed_at', 'reversal_reason']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tanggal hari raya pada payroll run THR (#2244). Null = nilai komponen THR dibayar apa adanya, seperti sebelumnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('payroll_runs', 'holiday_date')) {
            return;
        }

        Schema::table('payroll_runs', function (Blueprint $table): void {
            $table->date('holiday_date')->nullable()->after('run_type');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('payroll_runs', 'holiday_date')) {
            return;
        }

        Schema::table('payroll_runs', function (Blueprint $table): void {
            $table->dropColumn('holiday_date');
        });
    }
};

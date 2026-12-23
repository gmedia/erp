<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anggaran milik satu perusahaan (#1945). Anggaran lama mengikuti perusahaan pembuatnya: penempatan aktif terawal, lalu
 * perusahaan default (selaras CompanyScopeResolver).
 */
return new class extends Migration
{
    private const TABLE = 'budgets';

    private const INDEX = 'budgets_company_fy_status_idx';

    private const CREATOR_COMPANY = '(SELECT employments.company_id
        FROM employees
        JOIN employments ON employments.employee_id = employees.id AND employments.is_current = 1
        WHERE employees.user_id = budgets.created_by
        ORDER BY employments.id
        LIMIT 1)';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'company_id')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('companies')->restrictOnDelete();
            });
        }

        $defaultCompanyId = (int) DB::table('companies')->orderByDesc('is_default')->orderBy('id')->value('id');

        DB::table(self::TABLE)->whereNull('company_id')->update([
            'company_id' => DB::raw('COALESCE(' . self::CREATOR_COMPANY . ", {$defaultCompanyId})"),
        ]);

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id')->nullable(false)->change();
        });

        if (! Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->index(['company_id', 'fiscal_year_id', 'status'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'company_id')) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropForeign(['company_id']);
        });

        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
            });
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropColumn('company_id');
        });
    }
};

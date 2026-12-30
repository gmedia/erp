<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kategori laba rugi PSAK 118 per akun pendapatan/beban (#2249). Null = ikut bawaan IncomeStatementCategoryResolver.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('accounts', 'income_statement_category')) {
            return;
        }

        Schema::table('accounts', function (Blueprint $table): void {
            $table->enum('income_statement_category', ['operating', 'investing', 'financing', 'income_tax', 'discontinued'])
                ->nullable()
                ->after('sub_type');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('accounts', 'income_statement_category')) {
            return;
        }

        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('income_statement_category');
        });
    }
};

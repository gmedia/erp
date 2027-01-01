<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom rujukan API eksternal v1 (Issue #2306).
 *
 * - `customers.code`: kode pelanggan publik untuk `customer_code` pada endpoint tulis eksternal.
 * - `product_categories.code` / `units.code`: kode publik untuk resolusi `category_code`/`unit_code`.
 * - `product_categories.company_id` / `units.company_id`: opsional; null berarti master data bersama
 *   (perilaku lama), terisi berarti hanya boleh dirujuk perusahaan tersebut.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'code')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->string('code', 64)->nullable()->after('ulid');
                $table->index(['company_id', 'code'], 'customers_company_code_idx');
            });
        }

        if (! Schema::hasColumn('product_categories', 'code')) {
            Schema::table('product_categories', function (Blueprint $table): void {
                $table->string('code', 64)->nullable()->after('ulid');
            });
        }

        if (! Schema::hasColumn('product_categories', 'company_id')) {
            Schema::table('product_categories', function (Blueprint $table): void {
                $table->foreignId('company_id')->nullable()->after('code')
                    ->constrained('companies')->restrictOnDelete();
                $table->index(['company_id', 'code'], 'product_categories_company_code_idx');
            });
        }

        if (! Schema::hasColumn('units', 'code')) {
            Schema::table('units', function (Blueprint $table): void {
                $table->string('code', 64)->nullable()->after('ulid');
            });
        }

        if (! Schema::hasColumn('units', 'company_id')) {
            Schema::table('units', function (Blueprint $table): void {
                $table->foreignId('company_id')->nullable()->after('code')
                    ->constrained('companies')->restrictOnDelete();
                $table->index(['company_id', 'code'], 'units_company_code_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('units', 'units_company_code_idx')) {
            Schema::table('units', function (Blueprint $table): void {
                $table->dropIndex('units_company_code_idx');
            });
        }

        if (Schema::hasColumn('units', 'company_id')) {
            Schema::table('units', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('company_id');
            });
        }

        if (Schema::hasColumn('units', 'code')) {
            Schema::table('units', function (Blueprint $table): void {
                $table->dropColumn('code');
            });
        }

        if (Schema::hasIndex('product_categories', 'product_categories_company_code_idx')) {
            Schema::table('product_categories', function (Blueprint $table): void {
                $table->dropIndex('product_categories_company_code_idx');
            });
        }

        if (Schema::hasColumn('product_categories', 'company_id')) {
            Schema::table('product_categories', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('company_id');
            });
        }

        if (Schema::hasColumn('product_categories', 'code')) {
            Schema::table('product_categories', function (Blueprint $table): void {
                $table->dropColumn('code');
            });
        }

        if (Schema::hasIndex('customers', 'customers_company_code_idx')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->dropIndex('customers_company_code_idx');
            });
        }

        if (Schema::hasColumn('customers', 'code')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->dropColumn('code');
            });
        }
    }
};

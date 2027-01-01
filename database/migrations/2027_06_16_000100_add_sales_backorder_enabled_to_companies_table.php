<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengaturan backorder per perusahaan (#2281).
 *
 * Nilai `null` berarti mengikuti pengaturan instalasi global `sales_backorder_enabled`;
 * `true`/`false` menimpa perilaku untuk perusahaan tersebut.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'sales_backorder_enabled')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->boolean('sales_backorder_enabled')->nullable()->after('portal_enabled');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('companies', 'sales_backorder_enabled')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('sales_backorder_enabled');
        });
    }
};

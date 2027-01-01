<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kontrol anggaran pembelian per perusahaan (#2288): `off` (bawaan, non-breaking), `warn`, atau `block`.
 * Idempoten untuk `migrate:fresh` maupun upgrade bertahap.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'budget_control_mode')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->string('budget_control_mode', 16)->default('off')->after('portal_enabled');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('companies', 'budget_control_mode')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('budget_control_mode');
        });
    }
};

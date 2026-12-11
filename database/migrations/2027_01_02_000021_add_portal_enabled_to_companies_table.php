<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gerbang portal per perusahaan (T5B-PR1, #1292).
 *
 * Setting `portal_enabled` global tidak ber-`company_id`, sehingga mengaktifkan portal untuk
 * satu perusahaan diam-diam membuka perusahaan lain. Kolom ini menggantikannya: bawaan `false`,
 * dan hanya perusahaan dengan `portal_enabled = true` + `is_active = true` yang boleh memakai portal.
 *
 * Idempoten: kolom dilewati bila sudah ada, baik pada `migrate:fresh` maupun upgrade bertahap.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'portal_enabled')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->boolean('portal_enabled')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('companies', 'portal_enabled')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('portal_enabled');
        });
    }
};

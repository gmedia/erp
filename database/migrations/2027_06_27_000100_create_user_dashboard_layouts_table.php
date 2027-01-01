<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Layout widget dasbor per pengguna per perusahaan (#2308).
 *
 * Satu baris per (user_id, company_id) menyimpan preferensi tampilan widget dasbor
 * sebagai JSON berisi kunci allowlist DashboardWidgetCatalog. FK memakai cascadeOnDelete
 * agar penghapusan user/perusahaan tidak meninggalkan layout yatim.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_dashboard_layouts')) {
            return;
        }

        Schema::create('user_dashboard_layouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->json('layout_json');
            $table->timestamps();

            $table->unique(['user_id', 'company_id'], 'user_dashboard_layouts_user_company_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_dashboard_layouts');
    }
};

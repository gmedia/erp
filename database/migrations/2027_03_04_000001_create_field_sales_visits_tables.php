<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi Field Sales GPS Check-in (T6C-FS-PR1, #1456): kunjungan sales dan fotonya.
 *
 * - field_sales_visits: kunjungan sales dengan koordinat check-in/check-out, status
 *   (planned|checked_in|completed|cancelled), persetujuan (consent_given_at), dan
 *   batas retensi (retention_until) karena koordinat merupakan data pribadi (UU PDP).
 * - field_sales_visit_photos: foto kunjungan (diunggah lewat chunk upload) beserta
 *   metadata waktu dan koordinat pengambilan.
 *
 * Aditif: tidak mengubah tabel CRM atau tabel lain yang sudah ada.
 * FK ke branch/company memakai restrictOnDelete (aturan ZeroRework: tenant FK tidak boleh nullOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_sales_visits', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('sales_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('crm_lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->timestamp('check_in_at');
            $table->decimal('check_in_lat', 10, 7);
            $table->decimal('check_in_lng', 10, 7);
            $table->decimal('check_in_accuracy_m', 8, 2)->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->decimal('check_out_lat', 10, 7)->nullable();
            $table->decimal('check_out_lng', 10, 7)->nullable();
            $table->string('status', 32)->default('checked_in');
            $table->string('purpose', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('consent_given_at')->nullable();
            $table->date('retention_until')->nullable();
            $table->timestamps();

            $table->index('company_id');
            $table->index('branch_id');
            $table->index('sales_user_id');
            $table->index('status');
            $table->index('check_in_at');
            $table->index('customer_id');
            $table->index('crm_lead_id');
        });

        Schema::create('field_sales_visit_photos', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('field_sales_visit_id')
                ->constrained('field_sales_visits')
                ->cascadeOnDelete();
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->timestamps();

            $table->index('field_sales_visit_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_sales_visit_photos');
        Schema::dropIfExists('field_sales_visits');
    }
};

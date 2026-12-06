<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Faktur Pajak, Faktur Pengganti & Nota Retur (T1A-PR4, blueprint §3.2-D).
 *
 * - Nomor faktur unik per (cabang, arah, replacement_sequence): setiap Faktur Pengganti menerima
 *   nomor seri sendiri dari DJP, dan Faktur Pengganti ke-2+ boleh memakai nomor yang sama
 *   dengan urutan pengganti berbeda (aturan NSFP DJP).
 * - Baris asal tidak pernah dihapus saat diganti (audit 10 tahun UU KUP); replaced_tax_invoice_id
 *   memakai restrictOnDelete untuk mencegah penghapusan rantai.
 * - coretax_export_batch_id sengaja tanpa FK: tabel coretax_export_batches dibuat di T1A-PR6.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_invoices', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->string('direction', 16);
            $table->string('document_kind', 24);
            $table->morphs('source', 'tax_invoices_source_idx');
            $table->foreignId('replaced_tax_invoice_id')->nullable()->constrained('tax_invoices')->restrictOnDelete();
            $table->string('tax_invoice_number', 64);
            $table->string('transaction_code', 16)->nullable();
            $table->unsignedInteger('replacement_sequence')->default(0);
            $table->date('tax_date');
            $table->unsignedTinyInteger('tax_period_month');
            $table->unsignedSmallInteger('tax_period_year');
            $table->string('counterparty_name', 255);
            $table->string('counterparty_npwp_16', 16)->nullable();
            $table->string('counterparty_nik', 16)->nullable();
            $table->string('counterparty_nitku_22', 22)->nullable();
            $table->text('counterparty_address')->nullable();
            $table->string('currency', 3)->default('IDR');
            $table->decimal('tax_exchange_rate', 18, 6)->default(1.000000);
            $table->decimal('dpp_idr', 18, 2);
            $table->decimal('ppn_idr', 18, 2);
            $table->decimal('ppnbm_idr', 18, 2)->default(0.00);
            $table->string('status', 24)->default('draft');
            $table->unsignedBigInteger('coretax_export_batch_id')->nullable()->index();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['branch_id', 'direction', 'tax_invoice_number', 'replacement_sequence'],
                'tax_invoices_branch_direction_number_unique',
            );
            $table->index(['branch_id', 'tax_period_year', 'tax_period_month', 'direction', 'status'], 'tax_invoices_period_status_idx');
            $table->index('replaced_tax_invoice_id', 'tax_invoices_replaced_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_invoices');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dukungan API portal vendor (T5B-PR4, #1295).
 *
 * - `chunked_uploads`: pemilik dapat berupa akun portal (bukan hanya `users`), dan setiap
 *   unggahan portal dikunci ke `(company_id, portal_account_id)` agar vendor lain tidak dapat
 *   menyelesaikan atau memakai token unggahan milik vendor lain.
 * - `purchase_orders`: jejak konfirmasi/acknowledge vendor tanpa mengubah status pipeline internal.
 * - `supplier_bills`: asal pengajuan portal dan lampiran privat hasil chunk upload.
 * - `supplier_bill_items`: tautan eksplisit ke baris PO agar kuantitas tagihan dapat divalidasi
 *   dan dicegah melebihi kuantitas yang dipesan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chunked_uploads', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->change();
            $table->foreignId('portal_account_id')
                ->nullable()
                ->after('user_id')
                ->constrained('portal_accounts')
                ->cascadeOnDelete();
            $table->foreignId('company_id')
                ->nullable()
                ->after('portal_account_id')
                ->constrained('companies')
                ->cascadeOnDelete();
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->timestamp('supplier_acknowledged_at')->nullable()->after('approved_at');
            // Nama constraint eksplisit: nama konvensional Laravel melebihi batas 64 karakter MariaDB.
            $table->unsignedBigInteger('supplier_acknowledged_by_portal_account_id')
                ->nullable()
                ->after('supplier_acknowledged_at');
            $table->foreign('supplier_acknowledged_by_portal_account_id', 'po_supplier_ack_portal_account_fk')
                ->references('id')
                ->on('portal_accounts')
                ->nullOnDelete();
        });

        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->foreignId('portal_account_id')
                ->nullable()
                ->after('created_by')
                ->constrained('portal_accounts')
                ->nullOnDelete();
            $table->string('attachment_path')->nullable()->after('notes');
            $table->string('attachment_original_name')->nullable()->after('attachment_path');
        });

        Schema::table('supplier_bill_items', function (Blueprint $table): void {
            $table->foreignId('purchase_order_item_id')
                ->nullable()
                ->after('supplier_bill_id')
                ->constrained('purchase_order_items')
                ->nullOnDelete();
            $table->index('purchase_order_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_bill_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('purchase_order_item_id');
        });

        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('portal_account_id');
            $table->dropColumn(['attachment_path', 'attachment_original_name']);
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropForeign('po_supplier_ack_portal_account_fk');
            $table->dropColumn(['supplier_acknowledged_by_portal_account_id', 'supplier_acknowledged_at']);
        });

        // Baris unggahan portal tidak punya `user_id`; hapus sebelum kolom dikembalikan NOT NULL.
        DB::table('chunked_uploads')->whereNull('user_id')->delete();

        Schema::table('chunked_uploads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('company_id');
            $table->dropConstrainedForeignId('portal_account_id');
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};

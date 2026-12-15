<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi konektor marketplace (T6C-MKT-PR1, #1460): koneksi, pemetaan produk/pesanan,
 * dan log sinkronisasi.
 *
 * - marketplace_connections: satu koneksi penyedia marketplace per perusahaan. `credentials`
 *   dan `webhook_secret` disimpan terenkripsi (cast di model), tidak pernah dikembalikan ke klien.
 * - marketplace_product_mappings: peta produk ERP ke id produk/SKU eksternal per koneksi.
 * - marketplace_order_mappings: peta pesanan eksternal ke sales order ERP (opsional).
 * - marketplace_sync_logs: jejak sinkronisasi masuk/keluar per koneksi.
 *
 * Aditif: tidak mengubah tabel yang sudah ada.
 * FK ke branch/company memakai restrictOnDelete (aturan ZeroRework: tenant FK tidak boleh nullOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_connections', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('name', 255);
            $table->text('credentials')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->json('config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['company_id', 'provider', 'name'],
                'marketplace_connections_company_provider_name_unique',
            );
            $table->index(['company_id', 'provider', 'is_active'], 'marketplace_connections_scope_index');
            $table->index('branch_id', 'marketplace_connections_branch_index');
        });

        Schema::create('marketplace_product_mappings', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('marketplace_connection_id')
                ->constrained('marketplace_connections')
                ->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('external_product_id', 255);
            $table->string('external_sku', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(
                ['marketplace_connection_id', 'external_product_id'],
                'marketplace_product_mappings_connection_external_unique',
            );
            $table->index(
                ['marketplace_connection_id', 'is_active'],
                'marketplace_product_mappings_connection_active_index',
            );
            $table->index('product_id', 'marketplace_product_mappings_product_index');
        });

        Schema::create('marketplace_order_mappings', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('marketplace_connection_id')
                ->constrained('marketplace_connections')
                ->cascadeOnDelete();
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->nullOnDelete();
            $table->string('external_order_id', 255);
            $table->string('external_status', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['marketplace_connection_id', 'external_order_id'],
                'marketplace_order_mappings_connection_external_unique',
            );
            $table->index(
                ['marketplace_connection_id', 'external_status'],
                'marketplace_order_mappings_connection_status_index',
            );
            $table->index('sales_order_id', 'marketplace_order_mappings_sales_order_index');
        });

        Schema::create('marketplace_sync_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('marketplace_connection_id')
                ->constrained('marketplace_connections')
                ->cascadeOnDelete();
            $table->string('direction', 16);
            $table->string('entity_type', 32);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('status', 16);
            $table->text('message')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(
                ['marketplace_connection_id', 'status'],
                'marketplace_sync_logs_connection_status_index',
            );
            $table->index(['entity_type', 'entity_id'], 'marketplace_sync_logs_entity_index');
            $table->index('created_at', 'marketplace_sync_logs_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_sync_logs');
        Schema::dropIfExists('marketplace_order_mappings');
        Schema::dropIfExists('marketplace_product_mappings');
        Schema::dropIfExists('marketplace_connections');
    }
};

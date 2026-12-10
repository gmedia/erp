<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi Payment Gateway (T5B-PG-PR1, #1195): konfigurasi per perusahaan, intent pembayaran, dan
 * log event webhook. Kredensial disimpan terenkripsi; seluruh FK bisnis RESTRICT kecuali
 * `payment_intents.settled_bank_reconciliation_item_id` (SET NULL, karena rekonsiliasi bank menghapus
 * ulang `items()` saat diperbarui; blueprint dokfin §3.3-B); kolom waktu bisnis memakai DATETIME
 * (bukan TIMESTAMP, aman dari batas tahun 2038).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_gateway_configs', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('driver', 40);
            $table->string('display_label', 100);
            $table->boolean('is_active')->default(false);
            $table->boolean('is_sandbox')->default(true);
            $table->text('credentials_encrypted');
            $table->text('webhook_secret_encrypted');
            $table->json('supported_channels');
            $table->string('fee_bearing_mode', 20)->default('merchant');
            $table->foreignId('clearing_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('settlement_bank_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('fee_expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'driver']);
        });

        Schema::create('payment_intents', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('payment_gateway_config_id')->constrained('payment_gateway_configs')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('customer_invoice_id')->nullable()->constrained('customer_invoices')->restrictOnDelete();
            $table->foreignId('customer_subscription_id')->nullable()->constrained('customer_subscriptions')->restrictOnDelete();
            $table->string('merchant_reference', 64)->unique();
            $table->string('provider_intent_id', 128)->nullable();
            $table->string('idempotency_key', 64);
            $table->string('channel_category', 32);
            $table->string('channel_code', 32);
            $table->char('currency', 3)->default('IDR');
            $table->decimal('exchange_rate', 18, 6)->default('1.000000');
            $table->decimal('requested_amount', 18, 2);
            $table->decimal('customer_surcharge_amount', 18, 2)->default('0.00');
            $table->decimal('paid_gross_amount', 18, 2)->default('0.00');
            $table->decimal('gateway_fee_amount', 18, 2)->default('0.00');
            $table->decimal('net_settled_amount', 18, 2)->default('0.00');
            $table->json('presentation_payload')->nullable();
            $table->string('status', 32);
            $table->foreignId('ar_receipt_id')->nullable()->constrained('ar_receipts')->restrictOnDelete();
            $table->foreignId('fee_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('settled_bank_reconciliation_item_id')->nullable();
            $table->foreignId('settlement_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->string('settlement_batch_ref', 128)->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->foreign('settled_bank_reconciliation_item_id', 'pi_settled_bank_recon_item_fk')
                ->references('id')->on('bank_reconciliation_items')->nullOnDelete();

            $table->unique(['company_id', 'idempotency_key'], 'pi_company_idempotency_uniq');
            $table->index(['payment_gateway_config_id', 'provider_intent_id'], 'pi_config_provider_intent_idx');
            $table->index(['company_id', 'settlement_batch_ref'], 'pi_company_settlement_batch_idx');
            $table->index(['company_id', 'status', 'expires_at'], 'pi_company_status_expires_idx');
            $table->index(['payment_gateway_config_id', 'status', 'paid_at'], 'pi_config_status_paid_idx');
        });

        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('payment_gateway_config_id')->constrained('payment_gateway_configs')->restrictOnDelete();
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->string('driver', 40);
            $table->string('provider_event_id', 191);
            $table->char('payload_sha256', 64);
            $table->boolean('signature_verified')->default(false);
            $table->string('processing_status', 32);
            $table->json('headers_redacted');
            $table->json('raw_payload');
            $table->text('error_message')->nullable();
            $table->dateTime('received_at');
            $table->dateTime('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['payment_gateway_config_id', 'provider_event_id'], 'pwe_config_provider_event_uniq');
            $table->index(['processing_status', 'received_at'], 'pwe_status_received_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_intents');
        Schema::dropIfExists('payment_gateway_configs');
    }
};

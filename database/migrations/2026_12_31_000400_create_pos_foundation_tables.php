<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi POS native (T6C-POS-PR1, #1244): terminal, shift kasir, mutasi kas laci, dan sesi
 * handshake PKCE. FK bisnis RESTRICT; hanya sesi auth internal yang SET NULL. Kolom waktu domain
 * memakai DATETIME (bukan TIMESTAMP, aman dari batas tahun 2038).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_terminals', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            // Kompatibilitas maju dengan Track 5C-1 (Bin/Rack/Zone); tanpa FK karena tabelnya belum ada.
            $table->unsignedBigInteger('default_bin_id')->nullable()->index();
            $table->string('code', 50);
            $table->string('name', 150);
            $table->string('device_identity_hash', 128)->nullable();
            $table->foreignId('cash_drawer_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('default_walkin_customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('payment_gateway_config_id')->nullable()->constrained('payment_gateway_configs')->restrictOnDelete();
            $table->boolean('require_payment_proof')->default(false);
            $table->integer('rounding_step')->default(0);
            $table->text('receipt_header')->nullable();
            $table->text('receipt_footer')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'pos_terminals_company_code_uniq');
            $table->unique(['company_id', 'device_identity_hash'], 'pos_terminals_company_device_uniq');
            $table->index(['company_id', 'branch_id', 'is_active'], 'pos_terminals_company_branch_active_idx');
        });

        Schema::create('pos_auth_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('auth_id')->unique();
            $table->string('code_challenge', 128);
            $table->string('code_challenge_method', 16)->default('S256');
            $table->string('state', 128);
            $table->string('redirect_uri', 255);
            $table->char('code_hash', 64)->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('pos_terminal_id')->nullable()->constrained('pos_terminals')->nullOnDelete();
            $table->dateTime('code_expires_at')->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('pos_shifts', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('pos_terminal_id')->constrained('pos_terminals')->restrictOnDelete();
            $table->string('shift_number', 64);
            $table->foreignId('cashier_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_variance_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('opened_at');
            $table->dateTime('closed_at')->nullable();
            $table->decimal('opening_cash_amount', 18, 2)->default('0.00');
            $table->decimal('expected_cash_amount', 18, 2)->default('0.00');
            $table->decimal('counted_cash_amount', 18, 2)->nullable();
            $table->decimal('cash_variance_amount', 18, 2)->default('0.00');
            $table->string('status', 32)->default('open');
            $table->foreignId('closing_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->string('client_idempotency_key', 100);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'shift_number'], 'pos_shifts_company_number_uniq');
            $table->unique(['company_id', 'client_idempotency_key'], 'pos_shifts_company_idempotency_uniq');
            $table->index(['company_id', 'pos_terminal_id', 'status'], 'pos_shifts_company_terminal_status_idx');
        });

        Schema::create('pos_cash_movements', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('pos_shift_id')->constrained('pos_shifts')->restrictOnDelete();
            $table->string('movement_type', 32);
            $table->decimal('amount', 18, 2);
            $table->foreignId('counter_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('reason', 255)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->string('client_idempotency_key', 100);
            $table->timestamps();

            $table->unique(['company_id', 'client_idempotency_key'], 'pos_cash_movements_company_idempotency_uniq');
            $table->index(['company_id', 'pos_shift_id', 'movement_type'], 'pos_cash_movements_company_shift_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_cash_movements');
        Schema::dropIfExists('pos_shifts');
        Schema::dropIfExists('pos_auth_sessions');
        Schema::dropIfExists('pos_terminals');
    }
};

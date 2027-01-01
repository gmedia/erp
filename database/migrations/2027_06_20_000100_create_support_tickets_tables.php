<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer support tickets and comments (#2291).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('support_tickets')) {
            Schema::create('support_tickets', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('ticket_number', 64);
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->foreignId('customer_invoice_id')->nullable()->constrained('customer_invoices')->nullOnDelete();
                $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->nullOnDelete();
                $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('portal_account_id')->nullable()->constrained('portal_accounts')->nullOnDelete();
                $table->string('subject', 200);
                $table->text('description');
                $table->string('category', 20)->default('general');
                $table->string('priority', 20)->default('normal');
                $table->string('status', 30)->default('open');
                $table->dateTime('first_response_due_at');
                $table->dateTime('resolution_due_at');
                $table->dateTime('first_responded_at')->nullable();
                $table->dateTime('resolved_at')->nullable();
                $table->dateTime('closed_at')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'ticket_number'], 'support_tickets_company_number_unique');
                $table->index(['company_id', 'status', 'resolution_due_at'], 'st_company_status_res_due_idx');
                $table->index(['company_id', 'status', 'first_response_due_at'], 'st_company_status_fr_due_idx');
                $table->index(['company_id', 'customer_id', 'status'], 'st_company_customer_status_idx');
                $table->index(['company_id', 'assigned_to_user_id', 'status'], 'st_company_assignee_status_idx');
            });
        }

        if (! Schema::hasTable('support_ticket_comments')) {
            Schema::create('support_ticket_comments', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('support_ticket_id')->constrained('support_tickets')->cascadeOnDelete();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->string('author_type', 20);
                $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('portal_account_id')->nullable()->constrained('portal_accounts')->nullOnDelete();
                $table->text('body');
                $table->boolean('is_internal')->default(false);
                $table->timestamps();

                $table->index(['support_ticket_id', 'is_internal', 'id'], 'stc_ticket_internal_id_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_comments');
        Schema::dropIfExists('support_tickets');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal pengakuan pendapatan ditangguhkan langganan (T4A-PR2b, #1090).
 *
 * Satu baris per bulan pengakuan untuk tagihan langganan multi-bulan di muka (kuartalan, semesteran, tahunan).
 * Saldo kewajiban `21310` diakui bertahap ke pendapatan `41200` oleh `RecognizeDeferredSubscriptionRevenueAction`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_revenue_schedules')) {
            return;
        }

        Schema::create('subscription_revenue_schedules', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('subscription_billing_record_id');
            $table->foreign('subscription_billing_record_id', 'sub_rev_sched_billing_record_fk')
                ->references('id')->on('subscription_billing_records')->restrictOnDelete();
            $table->foreignId('customer_subscription_id');
            $table->foreign('customer_subscription_id', 'sub_rev_sched_subscription_fk')
                ->references('id')->on('customer_subscriptions')->restrictOnDelete();
            $table->date('recognition_month');
            $table->decimal('amount', 15, 2);
            $table->foreignId('currency_id')->nullable()->constrained('currencies')->nullOnDelete();
            $table->decimal('exchange_rate', 18, 6)->default(1);
            $table->enum('status', ['pending', 'recognized', 'cancelled'])->default('pending');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->dateTime('recognized_at')->nullable();
            $table->foreignId('recognized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['subscription_billing_record_id', 'recognition_month'], 'sub_rev_sched_record_month_unique');
            $table->index(['status', 'recognition_month'], 'sub_rev_sched_status_month_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_revenue_schedules');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Upgrade aditif tabel langganan V2 (2026_05_02_000002) untuk Fase 4 (T4A-PR1, #1075).
 *
 * Tidak ada kolom V2 yang diubah atau dihapus; kolom yang sudah ada (mis. `is_active`, `notes`,
 * `next_billing_date`) dilewati lewat `Schema::hasColumn`. Baris eksisting diberi `ulid` (backfill)
 * dan `company_id` diisi dari perusahaan eksisting (tanpa default hardcoded).
 */
return new class extends Migration
{
    private const TABLES = ['subscription_plans', 'customer_subscriptions', 'subscription_billing_records'];

    public function up(): void
    {
        $this->upgradePlans();
        $this->upgradeSubscriptions();
        $this->upgradeBillingRecords();

        foreach (self::TABLES as $table) {
            $this->backfillUlids($table);
            $this->addUlidUnique($table);
            $this->addCompanyForeignKey($table);
        }
    }

    public function down(): void
    {
        $this->dropBillingRecordColumns();
        $this->dropSubscriptionColumns();
        $this->dropPlanColumns();
    }

    private function upgradePlans(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table): void {
            $this->addCommon($table, 'subscription_plans');

            if (! Schema::hasColumn('subscription_plans', 'code')) {
                $table->string('code', 40)->nullable();
            }
            if (! Schema::hasColumn('subscription_plans', 'currency_id')) {
                $table->foreignId('currency_id')->nullable()->constrained('currencies')->nullOnDelete();
            }
            if (! Schema::hasColumn('subscription_plans', 'tax_group_id')) {
                $table->foreignId('tax_group_id')->nullable()->constrained('tax_groups')->nullOnDelete();
            }
            if (! Schema::hasColumn('subscription_plans', 'revenue_account_id')) {
                $table->foreignId('revenue_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            }
            if (! Schema::hasColumn('subscription_plans', 'billing_interval_count')) {
                $table->unsignedSmallInteger('billing_interval_count')->default(1);
            }
            if (! Schema::hasColumn('subscription_plans', 'trial_days')) {
                $table->unsignedSmallInteger('trial_days')->default(0);
            }
            if (! Schema::hasColumn('subscription_plans', 'is_proratable')) {
                $table->boolean('is_proratable')->default(true);
            }
            if (! Schema::hasColumn('subscription_plans', 'is_active')) {
                $table->boolean('is_active')->default(true);
            }
        });

        if (! Schema::hasIndex('subscription_plans', 'subscription_plans_company_code_unique')) {
            Schema::table('subscription_plans', function (Blueprint $table): void {
                $table->unique(['company_id', 'code'], 'subscription_plans_company_code_unique');
            });
        }
    }

    private function upgradeSubscriptions(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table): void {
            $this->addCommon($table, 'customer_subscriptions');

            if (! Schema::hasColumn('customer_subscriptions', 'branch_id')) {
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            }
            if (! Schema::hasColumn('customer_subscriptions', 'subscription_number')) {
                $table->string('subscription_number', 40)->nullable()->unique();
            }
            if (! Schema::hasColumn('customer_subscriptions', 'currency_id')) {
                $table->foreignId('currency_id')->nullable()->constrained('currencies')->nullOnDelete();
            }
            if (! Schema::hasColumn('customer_subscriptions', 'quantity')) {
                $table->decimal('quantity', 12, 2)->default(1);
            }
            if (! Schema::hasColumn('customer_subscriptions', 'unit_price')) {
                $table->decimal('unit_price', 18, 2)->nullable();
            }
            if (! Schema::hasColumn('customer_subscriptions', 'next_billing_date')) {
                $table->date('next_billing_date')->nullable();
            }
            if (! Schema::hasColumn('customer_subscriptions', 'paused_at')) {
                $table->dateTime('paused_at')->nullable();
            }
            if (! Schema::hasColumn('customer_subscriptions', 'cancelled_at')) {
                $table->dateTime('cancelled_at')->nullable();
            }
            if (! Schema::hasColumn('customer_subscriptions', 'auto_post_invoice')) {
                $table->boolean('auto_post_invoice')->default(false);
            }
            if (! Schema::hasColumn('customer_subscriptions', 'recognize_deferred_revenue')) {
                $table->boolean('recognize_deferred_revenue')->default(false);
            }
            if (! Schema::hasColumn('customer_subscriptions', 'notes')) {
                $table->text('notes')->nullable();
            }
        });
    }

    private function upgradeBillingRecords(): void
    {
        Schema::table('subscription_billing_records', function (Blueprint $table): void {
            $this->addCommon($table, 'subscription_billing_records');

            if (! Schema::hasColumn('subscription_billing_records', 'branch_id')) {
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            }
            if (! Schema::hasColumn('subscription_billing_records', 'customer_invoice_id')) {
                $table->foreignId('customer_invoice_id')->nullable()->constrained('customer_invoices')->nullOnDelete();
            }
            if (! Schema::hasColumn('subscription_billing_records', 'idempotency_key')) {
                $table->string('idempotency_key', 120)->nullable()->unique();
            }
            if (! Schema::hasColumn('subscription_billing_records', 'period_start')) {
                $table->date('period_start')->nullable();
            }
            if (! Schema::hasColumn('subscription_billing_records', 'period_end')) {
                $table->date('period_end')->nullable();
            }
            if (! Schema::hasColumn('subscription_billing_records', 'prorated_amount')) {
                $table->decimal('prorated_amount', 18, 2)->nullable();
            }
            if (! Schema::hasColumn('subscription_billing_records', 'error_message')) {
                $table->text('error_message')->nullable();
            }
            if (! Schema::hasColumn('subscription_billing_records', 'billed_at')) {
                $table->dateTime('billed_at')->nullable();
            }
        });
    }

    /**
     * Kolom `ulid` (tanpa unique dulu, agar backfill baris eksisting aman) dan `company_id`
     * (tanpa FK dulu, agar default 1 tidak melanggar FK bila perusahaan 1 tidak ada).
     */
    private function addCommon(Blueprint $table, string $name): void
    {
        if (! Schema::hasColumn($name, 'ulid')) {
            $table->char('ulid', 26)->nullable();
        }
        if (! Schema::hasColumn($name, 'company_id')) {
            $table->unsignedBigInteger('company_id')->nullable();
        }
    }

    private function backfillUlids(string $table): void
    {
        DB::table($table)->whereNull('ulid')->select('id')->eachById(function (object $row) use ($table): void {
            DB::table($table)->where('id', $row->id)->update(['ulid' => strtolower((string) Str::ulid())]);
        });
    }

    private function addUlidUnique(string $table): void
    {
        $index = $table . '_ulid_unique';

        if (Schema::hasIndex($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
            $blueprint->unique('ulid', $index);
        });
    }

    private function addCompanyForeignKey(string $table): void
    {
        DB::table($table)
            ->whereNotNull('company_id')
            ->whereNotIn('company_id', DB::table('companies')->select('id'))
            ->update(['company_id' => null]);

        $foreign = $table . '_company_id_foreign';
        $existing = collect(Schema::getForeignKeys($table))->pluck('name')->all();

        if (in_array($foreign, $existing, true)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
        });
    }

    private function dropBillingRecordColumns(): void
    {
        $this->dropColumns(
            'subscription_billing_records',
            ['branch_id', 'customer_invoice_id', 'company_id'],
            ['idempotency_key', 'ulid'],
            ['period_start', 'period_end', 'prorated_amount', 'error_message', 'billed_at'],
        );
    }

    private function dropSubscriptionColumns(): void
    {
        $this->dropColumns(
            'customer_subscriptions',
            ['branch_id', 'currency_id', 'company_id'],
            ['subscription_number', 'ulid'],
            ['quantity', 'unit_price', 'paused_at', 'cancelled_at', 'auto_post_invoice', 'recognize_deferred_revenue'],
        );
    }

    private function dropPlanColumns(): void
    {
        // MariaDB: indeks unique (company_id, code) dipakai FK company_id, jadi FK harus dibuang DULU (Error 1553).
        $foreign = collect(Schema::getForeignKeys('subscription_plans'))->pluck('name')->all();

        if (in_array('subscription_plans_company_id_foreign', $foreign, true)) {
            Schema::table('subscription_plans', function (Blueprint $table): void {
                $table->dropForeign(['company_id']);
            });
        }

        if (Schema::hasIndex('subscription_plans', 'subscription_plans_company_code_unique')) {
            Schema::table('subscription_plans', function (Blueprint $table): void {
                $table->dropUnique('subscription_plans_company_code_unique');
            });
        }

        $this->dropColumns(
            'subscription_plans',
            ['currency_id', 'tax_group_id', 'revenue_account_id'],
            ['ulid'],
            ['company_id', 'code', 'billing_interval_count', 'trial_days', 'is_proratable'],
        );
    }

    /**
     * @param  list<string>  $foreignColumns  kolom ber-FK (FK + indeks dibuang dulu)
     * @param  list<string>  $uniqueColumns  kolom ber-unique (indeks dibuang dulu)
     * @param  list<string>  $plainColumns
     */
    private function dropColumns(string $table, array $foreignColumns, array $uniqueColumns, array $plainColumns): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($table, $foreignColumns, $uniqueColumns): void {
            foreach ($foreignColumns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $blueprint->dropConstrainedForeignId($column);
                }
            }
            foreach ($uniqueColumns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $blueprint->dropUnique([$column]);
                }
            }
        });

        $existing = array_values(array_filter($plainColumns, fn (string $column): bool => Schema::hasColumn($table, $column)));
        $existing = [...$existing, ...array_values(array_filter($uniqueColumns, fn (string $column): bool => Schema::hasColumn($table, $column)))];

        if ($existing !== []) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($existing));
        }
    }
};

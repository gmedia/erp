<?php

use App\Models\ApiKey;
use App\Models\ApPayment;
use App\Models\ArReceipt;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\BpaRule;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\DeliveryOrder;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PeriodClosing;
use App\Models\ProductionOrder;
use App\Models\ProductLot;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectMilestone;
use App\Models\ProjectRevenueRecognition;
use App\Models\ProjectTask;
use App\Models\ProjectTimesheet;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\SupplierBill;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\WebhookEndpoint;
use App\Models\WithholdingTaxSlip;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perusahaan pemilik di setiap baris log audit, supaya daftar per perusahaan bisa memakai indeks (#2017).
 *
 * Baris lama hanya diisi bila datanya masih ada dan mencatat perusahaannya. Sisanya tetap NULL dan dibaca dengan aturan
 * lama (lihat IndexAuditLogAction): data yang sudah dihapus, data bersama, data tanpa perusahaan, user dan profil HR
 * (mengikuti penempatan karyawannya), serta transaksi antar perusahaan (milik dua perusahaan). Perusahaan pelaku tidak
 * dipakai karena pelaku bisa pindah perusahaan atau mengubah data perusahaan lain.
 *
 * Aman diulang bila terhenti di tengah: hanya baris yang masih NULL yang diisi.
 */
return new class extends Migration
{
    private const CHUNK_SIZE = 10000;

    private const INDEX = 'activity_log_company_created_idx';

    private const FOREIGN_KEY = 'activity_log_company_id_foreign';

    /** Tipe data => tabel yang menyimpan `company_id`-nya sendiri. */
    private const OWNER_TABLES = [
        ApiKey::class => 'api_keys',
        ApPayment::class => 'ap_payments',
        ArReceipt::class => 'ar_receipts',
        BomHeader::class => 'bom_headers',
        BpaRule::class => 'bpa_rules',
        CoretaxExportBatch::class => 'coretax_export_batches',
        CoretaxExportTemplate::class => 'coretax_export_templates',
        CreditNote::class => 'credit_notes',
        CustomerInvoice::class => 'customer_invoices',
        CustomerSubscription::class => 'customer_subscriptions',
        DeliveryOrder::class => 'delivery_orders',
        JournalEntry::class => 'journal_entries',
        PayrollItem::class => 'payroll_items',
        PayrollRun::class => 'payroll_runs',
        PeriodClosing::class => 'period_closings',
        ProductionOrder::class => 'production_orders',
        ProductLot::class => 'product_lots',
        Project::class => 'projects',
        ProjectRevenueRecognition::class => 'project_revenue_recognitions',
        ProjectTimesheet::class => 'project_timesheets',
        SalesOrder::class => 'sales_orders',
        SalesQuotation::class => 'sales_quotations',
        SalesReturn::class => 'sales_returns',
        SubscriptionBillingRecord::class => 'subscription_billing_records',
        SubscriptionPlan::class => 'subscription_plans',
        SupplierBill::class => 'supplier_bills',
        TaxGroup::class => 'tax_groups',
        TaxInvoice::class => 'tax_invoices',
        TaxRule::class => 'tax_rules',
        WebhookEndpoint::class => 'webhook_endpoints',
        WithholdingTaxSlip::class => 'withholding_tax_slips',
    ];

    /** Tipe data => [tabelnya, kolom induk, tabel induk yang menyimpan `company_id`]. */
    private const CHILD_TABLES = [
        BomVersion::class => ['bom_versions', 'bom_header_id', 'bom_headers'],
        JournalEntryLine::class => ['journal_entry_lines', 'journal_entry_id', 'journal_entries'],
        ProjectMember::class => ['project_members', 'project_id', 'projects'],
        ProjectMilestone::class => ['project_milestones', 'project_id', 'projects'],
        ProjectTask::class => ['project_tasks', 'project_id', 'projects'],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('activity_log', 'company_id')) {
            Schema::table('activity_log', function (Blueprint $table): void {
                $table->unsignedBigInteger('company_id')->nullable()->after('id');
            });
        }

        // Diisi sebelum indeks dibuat, supaya setiap baris tidak memperbarui indeks satu per satu.
        foreach (self::OWNER_TABLES as $type => $table) {
            if ($this->hasColumns($table, ['company_id'])) {
                $this->backfill($type, $table, fn (Builder $logs): Builder => $logs
                    ->join('companies', 'companies.id', '=', "{$table}.company_id"));
            }
        }

        foreach (self::CHILD_TABLES as $type => [$table, $parentKey, $parentTable]) {
            if ($this->hasColumns($table, [$parentKey]) && $this->hasColumns($parentTable, ['company_id'])) {
                $this->backfill($type, $table, fn (Builder $logs): Builder => $logs
                    ->join($parentTable, "{$parentTable}.id", '=', "{$table}.{$parentKey}")
                    ->join('companies', 'companies.id', '=', "{$parentTable}.company_id"));
            }
        }

        if (! Schema::hasIndex('activity_log', self::INDEX)) {
            Schema::table('activity_log', function (Blueprint $table): void {
                // Urutan daftar: created_at lalu id. InnoDB sudah menyertakan id di ujung setiap indeks.
                $table->index(['company_id', 'created_at'], self::INDEX);
            });
        }

        if (! $this->hasForeignKey()) {
            Schema::table('activity_log', function (Blueprint $table): void {
                // @allow-null-on-delete: log audit tidak boleh menghalangi penghapusan perusahaan, dan barisnya harus tetap ada
                $table->foreign('company_id', self::FOREIGN_KEY)->references('id')->on('companies')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if ($this->hasForeignKey()) {
            Schema::table('activity_log', function (Blueprint $table): void {
                $table->dropForeign(self::FOREIGN_KEY);
            });
        }

        if (Schema::hasIndex('activity_log', self::INDEX)) {
            Schema::table('activity_log', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
            });
        }

        if (Schema::hasColumn('activity_log', 'company_id')) {
            Schema::table('activity_log', function (Blueprint $table): void {
                $table->dropColumn('company_id');
            });
        }
    }

    /**
     * Satu UPDATE per rentang id, supaya log besar tidak dikunci dalam satu transaksi panjang.
     *
     * @param  Closure(Builder): Builder  $joinCompany
     */
    private function backfill(string $type, string $table, Closure $joinCompany): void
    {
        $logs = fn (): Builder => DB::table('activity_log')
            ->where('activity_log.subject_type', $type)
            ->whereNull('activity_log.company_id');

        $firstId = $logs()->min('activity_log.id');

        if ($firstId === null) {
            return;
        }

        $lastId = (int) $logs()->max('activity_log.id');

        for ($from = (int) $firstId; $from <= $lastId; $from += self::CHUNK_SIZE) {
            $joinCompany($logs()
                ->whereBetween('activity_log.id', [$from, $from + self::CHUNK_SIZE - 1])
                ->join($table, "{$table}.id", '=', 'activity_log.subject_id'))
                ->update(['activity_log.company_id' => DB::raw('companies.id')]);
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasColumns(string $table, array $columns): bool
    {
        return Schema::hasTable($table) && Schema::hasColumns($table, $columns);
    }

    private function hasForeignKey(): bool
    {
        return in_array(self::FOREIGN_KEY, array_column(Schema::getForeignKeys('activity_log'), 'name'), true);
    }
};

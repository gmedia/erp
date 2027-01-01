<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\PermissionPreset;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Paket izin bawaan (#2039). Aman dijalankan ulang, dan wajib setelah PermissionSeeder.
 *
 * Paket mengikuti tugas pelaksana: tanpa persetujuan (`.approve`), pengesampingan batas (`.override_*`), penghapusan
 * (`.delete`), akses semua cabang atau perusahaan, dan izin admin. Hak seperti itu diberikan satu per satu.
 */
class PermissionPresetSeeder extends Seeder
{
    /**
     * Isi paket: modul => tindakan. `'supplier' => ['create']` berarti `supplier` dan `supplier.create`.
     *
     * @var array<string, array{name: string, description: string, permissions: array<string, list<string>>}>
     */
    public const PRESETS = [
        'finance' => [
            'name' => 'Keuangan',
            'description' => 'Jurnal, hutang dan piutang, kas dan bank, pajak, anggaran, serta laporan keuangan.',
            'permissions' => [
                'financial_dashboard' => [],
                'aging_dashboard' => [],
                'account' => ['create', 'edit'],
                'account_mapping' => [],
                'coa_version' => [],
                'fiscal_year' => [],
                'journal_entry' => ['create', 'edit'],
                'posting_journal' => ['edit'],
                'recurring_journal' => ['create', 'edit'],
                'period_closing' => [],
                'bank_reconciliation' => ['create', 'edit'],
                'ap_disbursement_batches' => ['create', 'export'],
                'budget' => ['create', 'edit'],
                'customer' => [],
                'supplier' => [],
                'supplier_bill' => ['create', 'edit'],
                'ap_payment' => ['create', 'edit'],
                'customer_invoice' => ['create', 'edit'],
                'ar_receipt' => ['create', 'edit'],
                'customer_down_payment' => ['create', 'edit'],
                'credit_note' => ['create', 'edit'],
                'kontrabon' => ['create', 'edit'],
                'post_dated_check' => ['create', 'edit'],
                'cash_advance' => ['disburse', 'settle'],
                'expense_claim' => ['post', 'pay'],
                'currency' => [],
                'exchange_rate' => ['create', 'edit'],
                'fx_revaluation' => ['create'],
                'tax_master' => [],
                'tax_report' => ['create', 'edit'],
                'coretax_export' => ['create'],
                'asset' => [],
                'asset_depreciation_run' => ['create', 'edit'],
                'general_ledger_report' => [],
                'trial_balance_report' => [],
                'balance_sheet_report' => [],
                'income_statement_report' => [],
                'cash_flow_report' => [],
                'cash_flow_forecast_report' => ['create', 'edit', 'export'],
                'comparative_report' => [],
                'budget_variance_report' => [],
                'ap_aging_report' => [],
                'ap_outstanding_report' => [],
                'ap_payment_history_report' => [],
                'ar_aging_report' => [],
                'ar_outstanding_report' => [],
                'customer_statement_report' => [],
            ],
        ],
        'sales' => [
            'name' => 'Penjualan',
            'description' => 'Pelanggan, penawaran, pesanan, retur, CRM, dan kunjungan lapangan.',
            'permissions' => [
                'customer' => ['create', 'edit'],
                'customer_category' => [],
                'product' => [],
                'product_category' => [],
                'product_price' => [],
                'sales_quotation' => ['create', 'edit', 'convert'],
                'sales_order' => ['create', 'edit'],
                'sales_promotion' => ['create', 'edit'],
                'delivery_order' => [],
                'customer_invoice' => [],
                'sales_return' => ['create', 'edit'],
                'crm_lead' => ['create', 'edit', 'convert'],
                'crm_opportunity' => ['create', 'edit', 'convert'],
                'crm_activity' => ['create', 'edit'],
                'omnichannel_inbox' => ['create', 'edit'],
                'field_sales_visit' => ['create', 'edit'],
                'stock_monitor' => [],
                'ar_aging_report' => [],
                'ar_outstanding_report' => [],
                'customer_statement_report' => [],
            ],
        ],
        'purchasing' => [
            'name' => 'Pembelian',
            'description' => 'Pemasok, permintaan dan pesanan pembelian, retur pemasok, serta biaya perolehan.',
            'permissions' => [
                'supplier' => ['create', 'edit'],
                'supplier_category' => [],
                'product' => [],
                'product_category' => [],
                'unit' => [],
                'warehouse' => [],
                'warehouse_reorder_point' => [],
                'purchase_request' => ['create', 'edit'],
                'purchase_rfq' => ['create', 'edit', 'award'],
                'purchase_order' => ['create', 'edit'],
                'blanket_agreement' => ['create', 'edit', 'activate', 'release', 'close'],
                'goods_receipt' => [],
                'supplier_return' => ['create', 'edit'],
                'landed_cost' => ['create', 'edit'],
                'supplier_bill' => [],
                'three_way_match_policy' => [],
                'stock_monitor' => [],
                'purchase_order_status_report' => [],
                'purchase_history_report' => [],
                'goods_receipt_report' => [],
                'ap_outstanding_report' => [],
            ],
        ],
        'warehouse' => [
            'name' => 'Gudang',
            'description' => 'Penerimaan, pengiriman, mutasi, penyesuaian, opname, dan lokasi penyimpanan.',
            'permissions' => [
                'product' => [],
                'product_category' => [],
                'unit' => [],
                'warehouse' => [],
                'warehouse_location' => ['create', 'edit'],
                'warehouse_putaway_rule' => ['create', 'edit'],
                'warehouse_pick_wave' => ['create', 'release', 'confirm_pick', 'confirm_sortation'],
                'warehouse_reorder_point' => ['create', 'edit'],
                'purchase_order' => [],
                'goods_receipt' => ['create', 'edit'],
                'supplier_return' => [],
                'sales_order' => [],
                'delivery_order' => ['create', 'edit', 'dispatch'],
                'sales_return' => [],
                'stock_transfer' => ['create', 'edit'],
                'stock_adjustment' => ['create', 'edit'],
                'inventory_stocktake' => ['create', 'edit'],
                'product_lot' => ['create', 'edit'],
                'product_serial' => ['edit'],
                'stock_movement' => [],
                'stock_monitor' => [],
                'wms_bin_occupancy_report' => [],
                'goods_receipt_report' => [],
                'stock_movement_report' => [],
                'stock_adjustment_report' => [],
                'inventory_stocktake_variance_report' => [],
            ],
        ],
        'hr' => [
            'name' => 'SDM',
            'description' => 'Data karyawan, absensi, cuti, lembur, jadwal kerja, rekrutmen, penilaian, dan persiapan penggajian.',
            'permissions' => [
                'branch' => [],
                'department' => ['create', 'edit'],
                'position' => ['create', 'edit'],
                'employee' => ['create', 'edit'],
                'hr_attendance' => ['create', 'edit', 'export'],
                'biometric_device' => [],
                'biometric_log' => [],
                'hr_leave' => ['create', 'edit'],
                'hr_overtime' => ['create', 'edit'],
                'shift_schedule' => ['pattern.create', 'pattern.edit', 'rotation.create', 'rotation.edit', 'swap.create', 'swap.edit'],
                'hr_payroll' => ['create', 'edit', 'calculate', 'submit'],
                'recruitment' => ['vacancy.create', 'vacancy.edit', 'applicant.create', 'applicant.edit', 'offer.create', 'offer.edit'],
                'performance' => ['cycle.create', 'cycle.edit', 'indicator.create', 'indicator.edit', 'appraisal.create', 'appraisal.edit'],
            ],
        ],
        // Hanya izin yang tidak membuka aksi tulis; dijaga PermissionPresetSeederTest.
        'executive_readonly' => [
            'name' => 'Eksekutif (Hanya Lihat)',
            'description' => 'Dasbor, laporan, dan dokumen utama tanpa hak mengubah data.',
            'permissions' => [
                'financial_dashboard' => [],
                'aging_dashboard' => [],
                'asset_dashboard' => [],
                'pipeline_dashboard' => [],
                'business_health_check' => ['view'],
                'approval_monitoring' => [],
                'customer' => [],
                'supplier' => [],
                'product' => [],
                'sales_quotation' => [],
                'sales_order' => [],
                'sales_promotion' => [],
                'delivery_order' => [],
                'customer_invoice' => [],
                'purchase_request' => [],
                'purchase_rfq' => [],
                'purchase_order' => [],
                'blanket_agreement' => [],
                'goods_receipt' => [],
                'supplier_bill' => [],
                'journal_entry' => [],
                'budget' => [],
                'asset' => [],
                'project' => [],
                'stock_monitor' => [],
                'general_ledger_report' => [],
                'trial_balance_report' => [],
                'balance_sheet_report' => [],
                'income_statement_report' => [],
                'cash_flow_report' => [],
                'cash_flow_forecast_report' => [],
                'comparative_report' => [],
                'budget_variance_report' => [],
                'ap_aging_report' => [],
                'ap_outstanding_report' => [],
                'ap_payment_history_report' => [],
                'ar_aging_report' => [],
                'ar_outstanding_report' => [],
                'customer_statement_report' => [],
                'inventory_valuation_report' => [],
                'stock_movement_report' => [],
                'stock_adjustment_report' => [],
                'inventory_stocktake_variance_report' => [],
                'purchase_order_status_report' => [],
                'purchase_history_report' => [],
                'goods_receipt_report' => [],
                'production_cost_variance_report' => [],
                'project_profitability_report' => [],
            ],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function permissionNames(string $code): array
    {
        $names = [];

        foreach (self::PRESETS[$code]['permissions'] as $module => $actions) {
            $names[] = $module;

            foreach ($actions as $action) {
                $names[] = "{$module}.{$action}";
            }
        }

        return $names;
    }

    public function run(): void
    {
        foreach (self::PRESETS as $code => $definition) {
            $names = self::permissionNames($code);
            $ids = Permission::query()->whereIn('name', $names)->pluck('id', 'name');
            $missing = array_diff($names, $ids->keys()->all());

            if ($missing !== []) {
                $this->command?->warn("Paket izin {$code}: izin belum ada di katalog, jalankan PermissionSeeder dulu: " . implode(', ', $missing));
            }

            // Paket kosong tidak bisa diterapkan, jadi tidak dibuat.
            if ($ids->isEmpty()) {
                continue;
            }

            DB::transaction(function () use ($code, $definition, $ids): void {
                PermissionPreset::query()
                    ->updateOrCreate(
                        ['is_system' => true, 'company_id' => null, 'code' => $code],
                        ['name' => $definition['name'], 'description' => $definition['description']],
                    )
                    ->permissions()
                    ->sync($ids->values()->all());
            });
        }
    }
}

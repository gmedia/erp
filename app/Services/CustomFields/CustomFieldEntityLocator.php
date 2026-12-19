<?php

namespace App\Services\CustomFields;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Asset;
use App\Models\CrmLead;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\Employee;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Penentu record route-bound untuk nilai field kustom (T6A-PR3, #1415; v2 #1637).
 *
 * Whitelist entity tertutup: string dari URL hanya dipetakan ke model di sini, tidak pernah dipakai
 * sebagai nama tabel/kelas. Record hanya ditemukan bila berada dalam perusahaan aktif DAN cabang yang
 * boleh diakses user. Kegagalan (tidak ada / perusahaan lain / cabang tidak diizinkan) selalu `null`,
 * sehingga pemanggil menjawab 404 yang sama (anti-oracle keberadaan).
 *
 * Record company-wide (`branch_id = NULL`, mis. jurnal/perintah produksi) hanya terlihat oleh pengguna
 * dengan `view_all_branches`; pengguna terbatas cabang tidak boleh mengaksesnya.
 *
 * Kolom `company_id` / `branch_id` dideteksi dari skema tabel, bukan ditebak per entity.
 */
final class CustomFieldEntityLocator
{
    /**
     * @var array<string, class-string<Model>>
     */
    private const MODELS = [
        'customers' => Customer::class,
        'suppliers' => Supplier::class,
        'products' => Product::class,
        'employees' => Employee::class,
        'assets' => Asset::class,
        'goods_receipts' => GoodsReceipt::class,
        'delivery_orders' => DeliveryOrder::class,
        'purchase_orders' => PurchaseOrder::class,
        'sales_orders' => SalesOrder::class,
        'customer_invoices' => CustomerInvoice::class,
        'supplier_bills' => SupplierBill::class,
        'projects' => Project::class,
        'production_orders' => ProductionOrder::class,
        'crm_leads' => CrmLead::class,
        'journal_entries' => JournalEntry::class,
    ];

    /**
     * Atribut tampilan aman untuk field `lookup` per entity. Sengaja tidak memuat PII mentah,
     * nomor rekening, NPWP/NIK, gaji, token, atau password.
     *
     * @var array<string, list<string>>
     */
    private const LOOKUP_ALLOWLIST = [
        'customers' => ['name', 'status'],
        'suppliers' => ['name', 'status'],
        'products' => ['code', 'name', 'type', 'status'],
        'employees' => ['employee_id', 'name'],
        'assets' => ['asset_code', 'name', 'status', 'condition', 'currency'],
        'goods_receipts' => ['gr_number', 'status', 'currency'],
        'delivery_orders' => ['delivery_number', 'status'],
        'purchase_orders' => ['po_number', 'status', 'currency', 'grand_total'],
        'sales_orders' => ['order_number', 'status', 'currency', 'grand_total'],
        'customer_invoices' => ['invoice_number', 'status', 'currency', 'grand_total'],
        'supplier_bills' => ['bill_number', 'status', 'currency', 'grand_total'],
        'projects' => ['project_number', 'name', 'status', 'billing_type'],
        'production_orders' => ['order_number', 'status'],
        'crm_leads' => ['lead_number', 'company_name', 'status', 'source', 'currency'],
        'journal_entries' => ['entry_number', 'status', 'journal_type'],
    ];

    /**
     * Atribut numerik host-model yang boleh dirujuk formula `calculated` per entity.
     *
     * @var array<string, list<string>>
     */
    private const NUMERIC_ATTRIBUTES = [
        'customers' => ['credit_limit', 'payment_terms_days'],
        'suppliers' => [],
        'products' => ['cost', 'selling_price', 'weight_kg', 'volume_m3', 'shelf_life_days'],
        'employees' => [],
        'assets' => [
            'purchase_cost', 'exchange_rate', 'base_purchase_cost', 'useful_life_months',
            'salvage_value', 'accumulated_depreciation', 'book_value',
        ],
        'goods_receipts' => ['exchange_rate', 'base_total_cost', 'subcontract_conversion_cost'],
        'delivery_orders' => [],
        'purchase_orders' => [
            'subtotal', 'tax_amount', 'discount_amount', 'grand_total', 'exchange_rate',
            'base_subtotal', 'base_tax_amount', 'base_grand_total',
        ],
        'sales_orders' => [
            'subtotal', 'discount_amount', 'tax_amount', 'grand_total', 'exchange_rate',
            'base_subtotal', 'base_tax_amount', 'base_grand_total', 'billed_amount',
        ],
        'customer_invoices' => [
            'subtotal', 'tax_amount', 'discount_amount', 'grand_total', 'exchange_rate',
            'base_subtotal', 'base_tax_amount', 'base_grand_total', 'amount_received',
            'credit_note_amount', 'amount_due',
        ],
        'supplier_bills' => [
            'subtotal', 'tax_amount', 'discount_amount', 'grand_total', 'exchange_rate',
            'base_subtotal', 'base_tax_amount', 'base_grand_total', 'amount_paid', 'amount_due',
        ],
        'projects' => ['contract_value', 'budget_amount'],
        'production_orders' => [
            'quantity', 'quantity_completed', 'quantity_scrapped', 'material_cost',
            'overhead_cost', 'variance_cost', 'total_cost',
        ],
        'crm_leads' => ['estimated_value'],
        'journal_entries' => [],
    ];

    /**
     * Izin modul tampilan per entity untuk gating field turunan (lookup/calculated).
     *
     * @var array<string, string>
     */
    private const MODULE_PERMISSIONS = [
        'customers' => 'customer',
        'suppliers' => 'supplier',
        'products' => 'product',
        'employees' => 'employee',
        'assets' => 'asset',
        'goods_receipts' => 'goods_receipt',
        'delivery_orders' => 'delivery_order',
        'purchase_orders' => 'purchase_order',
        'sales_orders' => 'sales_order',
        'customer_invoices' => 'customer_invoice',
        'supplier_bills' => 'supplier_bill',
        'projects' => 'project',
        'production_orders' => 'production_order',
        'crm_leads' => 'crm_lead',
        'journal_entries' => 'journal_entry',
    ];

    /**
     * Entity dokumen keuangan yang lookup-nya selalu memerlukan izin modul target.
     *
     * @var list<string>
     */
    private const FINANCIAL_DOCUMENT_ENTITIES = [
        'goods_receipts',
        'purchase_orders',
        'sales_orders',
        'customer_invoices',
        'supplier_bills',
        'journal_entries',
    ];

    /**
     * Atribut finansial host/target yang wajib izin modul saat diekspos lewat lookup/calculated.
     *
     * @var array<string, list<string>>
     */
    private const SENSITIVE_ATTRIBUTES = [
        'customers' => ['credit_limit', 'payment_terms_days'],
        'products' => ['cost', 'selling_price'],
        'assets' => [
            'purchase_cost', 'exchange_rate', 'base_purchase_cost', 'useful_life_months',
            'salvage_value', 'accumulated_depreciation', 'book_value',
        ],
        'goods_receipts' => ['exchange_rate', 'base_total_cost', 'subcontract_conversion_cost'],
        'purchase_orders' => [
            'subtotal', 'tax_amount', 'discount_amount', 'grand_total', 'exchange_rate',
            'base_subtotal', 'base_tax_amount', 'base_grand_total',
        ],
        'sales_orders' => [
            'subtotal', 'discount_amount', 'tax_amount', 'grand_total', 'exchange_rate',
            'base_subtotal', 'base_tax_amount', 'base_grand_total', 'billed_amount',
        ],
        'customer_invoices' => [
            'subtotal', 'tax_amount', 'discount_amount', 'grand_total', 'exchange_rate',
            'base_subtotal', 'base_tax_amount', 'base_grand_total', 'amount_received',
            'credit_note_amount', 'amount_due',
        ],
        'supplier_bills' => [
            'subtotal', 'tax_amount', 'discount_amount', 'grand_total', 'exchange_rate',
            'base_subtotal', 'base_tax_amount', 'base_grand_total', 'amount_paid', 'amount_due',
        ],
        'projects' => ['contract_value', 'budget_amount'],
        'production_orders' => ['material_cost', 'overhead_cost', 'variance_cost', 'total_cost'],
        'crm_leads' => ['estimated_value'],
    ];

    public function __construct(
        private readonly BranchScopeResolver $branches,
        private readonly CompanyScopeResolver $companies,
    ) {}

    /**
     * @return list<string>
     */
    public static function lookupAttributes(string $entity): array
    {
        return self::LOOKUP_ALLOWLIST[$entity] ?? [];
    }

    public static function isLookupAttributeAllowed(string $entity, string $attribute): bool
    {
        return in_array($attribute, self::LOOKUP_ALLOWLIST[$entity] ?? [], true);
    }

    /**
     * @return list<string>
     */
    public static function numericAttributes(string $entity): array
    {
        return self::NUMERIC_ATTRIBUTES[$entity] ?? [];
    }

    public static function modulePermission(string $entity): ?string
    {
        return self::MODULE_PERMISSIONS[$entity] ?? null;
    }

    public static function requiresModulePermissionForLookup(string $targetEntity, string $attribute): bool
    {
        return in_array($targetEntity, self::FINANCIAL_DOCUMENT_ENTITIES, true)
            || in_array($attribute, self::SENSITIVE_ATTRIBUTES[$targetEntity] ?? [], true);
    }

    public static function requiresModulePermissionForNumeric(string $entity, string $attribute): bool
    {
        return in_array($attribute, self::SENSITIVE_ATTRIBUTES[$entity] ?? [], true);
    }

    /**
     * Apakah entity termasuk whitelist (kunci sama dengan `CustomFieldDefinition::ENTITIES`).
     */
    public function isSupported(string $entity): bool
    {
        return isset(self::MODELS[$entity]);
    }

    /**
     * Temukan record dalam perusahaan + cabang yang boleh diakses. `null` = tidak terlihat (404 seragam).
     */
    public function find(string $entity, int $entityId, int $companyId, ?User $user): ?Model
    {
        if (! $this->isSupported($entity) || $entityId < 1) {
            return null;
        }

        $modelClass = self::MODELS[$entity];
        /** @var Builder<Model> $query */
        $query = $modelClass::query()->whereKey($entityId);

        $this->applyCompany($query, $companyId);
        $this->applyBranch($query, $companyId, $user);

        $record = $query->first();

        return $record instanceof Model ? $record : null;
    }

    /**
     * Batch resolver untuk field `lookup`: satu query per target entity, scope sama dengan `find()`.
     *
     * @param  list<int>  $entityIds
     * @return array<int, Model>
     */
    public function findMany(string $entity, array $entityIds, int $companyId, ?User $user): array
    {
        if (! $this->isSupported($entity) || $entityIds === []) {
            return [];
        }

        $modelClass = self::MODELS[$entity];
        /** @var Builder<Model> $query */
        $query = $modelClass::query()->whereIn($modelClass::query()->getModel()->getQualifiedKeyName(), $entityIds);

        $this->applyCompany($query, $companyId);
        $this->applyBranch($query, $companyId, $user);

        $records = [];
        foreach ($query->get() as $record) {
            $records[(int) $record->getKey()] = $record;
        }

        return $records;
    }

    /**
     * Daftar record yang terlihat user (perusahaan + cabang), dibatasi `$limit`. Dipakai ekspor nilai agar
     * cakupan sama persis dengan `find()` (satu definisi scope).
     *
     * @return list<Model>
     */
    public function visibleRecords(string $entity, int $companyId, ?User $user, ?int $onlyId, int $limit): array
    {
        if (! $this->isSupported($entity)) {
            return [];
        }

        $modelClass = self::MODELS[$entity];
        /** @var Builder<Model> $query */
        $query = $modelClass::query();

        $this->applyCompany($query, $companyId);
        $this->applyBranch($query, $companyId, $user);

        if ($onlyId !== null) {
            $query->whereKey($onlyId);
        }

        return $query->orderBy($query->getModel()->getQualifiedKeyName())->limit($limit)->get()->all();
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyCompany(Builder $query, int $companyId): void
    {
        $model = $query->getModel();

        if (Schema::hasColumn($model->getTable(), 'company_id')) {
            CompanyQueryScope::apply($query, $companyId);

            return;
        }

        if ($model instanceof Employee) {
            // Karyawan tanpa kolom company: perusahaan ditentukan oleh penempatan aktif.
            $query->whereHas('currentEmployment', fn (Builder $q) => $q->where('company_id', $companyId));

            return;
        }

        // Entity berbasis cabang saja: cabang harus milik perusahaan aktif (legacy tanpa company = default).
        $query->whereHas('branch', fn (Builder $branch) => $branch->where(fn (Builder $inner) => $inner
            ->where('company_id', $companyId)
            ->when(
                $companyId === $this->companies->defaultCompanyId(),
                fn (Builder $legacy) => $legacy->orWhereNull('company_id'),
            )));
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyBranch(Builder $query, int $companyId, ?User $user): void
    {
        $model = $query->getModel();

        // Tanpa cabang yang diizinkan, hasil harus kosong (fail-closed), bukan tanpa filter.
        $allowed = $this->branches->allowedBranchIds($user, $companyId);
        $branchIds = $allowed === [] ? [0] : $allowed;

        if ($model instanceof Employee) {
            $query->whereHas('currentEmployment', fn (Builder $q) => $q->whereIn('branch_id', $branchIds));

            return;
        }

        if ($model instanceof PurchaseOrder || $model instanceof GoodsReceipt) {
            $viewAll = $this->branches->userCanViewAllBranches($user);

            $query->whereHas('warehouse', function (Builder $warehouse) use ($branchIds, $viewAll): void {
                if ($viewAll) {
                    $warehouse->where(fn (Builder $inner) => $inner->whereIn('branch_id', $branchIds)->orWhereNull('branch_id'));

                    return;
                }

                $warehouse->whereIn('branch_id', $branchIds);
            });

            return;
        }

        if (Schema::hasColumn($model->getTable(), 'branch_id')) {
            $column = $model->qualifyColumn('branch_id');

            if ($this->branches->userCanViewAllBranches($user)) {
                // Record company-wide (`branch_id = NULL`) hanya boleh untuk pengguna view_all_branches.
                $query->where(fn (Builder $inner) => $inner->whereIn($column, $branchIds)->orWhereNull($column));

                return;
            }

            $query->whereIn($column, $branchIds);
        }
    }
}

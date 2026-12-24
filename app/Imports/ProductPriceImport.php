<?php

namespace App\Imports;

use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Models\Branch;
use App\Models\CustomerCategory;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Support\Company\CompanyQueryScope;

/**
 * Mata uang tidak ada di templat: seperti formulirnya, harga selalu IDR (nilai bawaan kolom).
 */
class ProductPriceImport extends CompanyMasterImport
{
    private const DEFAULT_MIN_QTY = 1;

    private const DEFAULT_PRIORITY = 0;

    private const CURRENCY = 'IDR';

    /**
     * @param  int|null  $writableBranchId  Satu-satunya cabang yang boleh ditulis pengguna; null = semua cabang dan harga global
     */
    public function __construct(int $companyId, private readonly ?int $writableBranchId = null)
    {
        parent::__construct($companyId);
    }

    public static function columns(): array
    {
        return [
            'product_code' => self::TEXT,
            'customer_category' => self::TEXT,
            'branch' => self::TEXT,
            'price' => self::NUMBER,
            'min_qty' => self::NUMBER,
            'priority' => self::NUMBER,
            'effective_from' => self::DATE,
            'effective_until' => self::DATE,
            'is_tax_inclusive' => self::OPTION,
            'is_active' => self::OPTION,
        ];
    }

    protected function identityColumn(): string
    {
        return 'product_code';
    }

    protected function identityKey(array $row, array $lookups): string
    {
        return implode('|', $this->priceKey($row, $lookups));
    }

    protected function identityIsTaken(array $row, array $lookups): bool
    {
        $prices = ProductPrice::query()->where('currency', self::CURRENCY);
        CompanyQueryScope::apply($prices, $this->companyId);

        foreach ($this->priceKey($row, $lookups) as $column => $value) {
            $prices->where($column, $value);
        }

        return $prices->exists();
    }

    protected function duplicateInFileMessage(string $value): string
    {
        return __('import_rows.price_duplicate_in_file', ['value' => $value]);
    }

    protected function alreadyExistsMessage(string $value): string
    {
        return __('import_rows.price_already_exists', ['value' => $value]);
    }

    protected function rules(): array
    {
        return [
            'product_code' => ['required', 'string'],
            'customer_category' => ['nullable', 'string'],
            'branch' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0.01', 'max:' . self::MAX_AMOUNT],
            'min_qty' => ['nullable', 'numeric', 'min:0.01', 'max:' . self::MAX_AMOUNT],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            // Hanya YYYY-MM-DD: 01/02/2026 bisa berarti 1 Februari atau 2 Januari.
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'is_tax_inclusive' => ['nullable', $this->optionRule(self::YES_NO)],
            'is_active' => ['nullable', $this->optionRule(self::YES_NO)],
        ];
    }

    protected function lookups(): array
    {
        $maps = $this->preloadLookupMaps([
            // Produk milik perusahaan diurutkan terakhir, jadi menang atas produk bersama dengan kode yang sama.
            'products' => [
                'model' => Product::class,
                'key' => 'code',
                'scope' => fn ($query) => $query->visibleToCompany($this->companyId)->orderBy('company_id'),
            ],
            'categories' => ['model' => CustomerCategory::class],
            'branches' => ['model' => Branch::class, 'scope' => fn ($query) => CompanyQueryScope::apply($query, $this->companyId)],
        ]);

        return [
            $this->lookupConfig($maps['products'], 'product_code', __('import_rows.entity_product'), 'product_id'),
            $this->lookupConfig($maps['categories'], 'customer_category', __('import_rows.entity_category'), 'customer_category_id', false),
            $this->lookupConfig($maps['branches'], 'branch', __('import_rows.entity_branch'), 'branch_id', false),
        ];
    }

    /**
     * Sama dengan formulir harga: pengguna satu cabang tidak boleh menulis harga global atau harga cabang lain.
     */
    protected function rejectRow(array $row, array $lookups): ?array
    {
        if ($this->writableBranchId === null || $lookups['branch_id'] === $this->writableBranchId) {
            return null;
        }

        return ['field' => 'branch', 'message' => __('import_rows.price_branch_not_allowed')];
    }

    protected function createRecord(array $row, array $lookups): void
    {
        ProductPrice::query()->create([
            'company_id' => $this->companyId,
            ...$this->priceKey($row, $lookups),
            'currency' => self::CURRENCY,
            'price' => $row['price'],
            'effective_until' => $row['effective_until'],
            'is_tax_inclusive' => $row['is_tax_inclusive'] === 'yes',
            'is_active' => $row['is_active'] !== 'no',
        ]);
    }

    /**
     * Dua harga dengan kunci yang sama tidak bisa dibedakan saat harga transaksi dipilih, kecuali dari urutan dibuatnya
     * ({@see ResolveProductPriceAction}).
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $lookups
     * @return array<string, mixed> kolom => nilai seperti yang tersimpan
     */
    private function priceKey(array $row, array $lookups): array
    {
        return [
            'product_id' => $lookups['product_id'],
            'customer_category_id' => $lookups['customer_category_id'],
            'branch_id' => $lookups['branch_id'],
            'min_qty' => number_format((float) ($row['min_qty'] ?? self::DEFAULT_MIN_QTY), 2, '.', ''),
            'priority' => (int) ($row['priority'] ?? self::DEFAULT_PRIORITY),
            'effective_from' => $row['effective_from'],
        ];
    }
}

<?php

namespace App\Services\DataMigration\Commit;

use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\MigrationBatch;
use App\Models\MigrationBatchRecord;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Pelanggan/pemasok untuk commit cutover (T7A-PR4, #1600).
 *
 * Tabel `customers`/`suppliers` tidak memiliki kolom kode, sehingga kode sumber (`customer_code`/
 * `supplier_code`) disimpan di `migration_batch_records.metadata.external_code` dan dipakai sebagai indeks
 * rujukan: baris dokumen terbuka (AR/AP) menemukan pihak lawan lewat jejak ini, lalu nama persis, dan bila
 * belum ada dibuatkan pihak lawan minimal agar FK dokumen selalu valid. Semua pembuatan tercatat di batch
 * sehingga rollback dapat membersihkannya.
 */
final class CutoverPartnerProvisioner
{
    public const KIND_CUSTOMER = 'customer';

    public const KIND_SUPPLIER = 'supplier';

    public const EXTERNAL_CODE_KEY = 'external_code';

    /**
     * @var array<string, class-string<Customer|Supplier>>
     */
    private const MODELS = [
        self::KIND_CUSTOMER => Customer::class,
        self::KIND_SUPPLIER => Supplier::class,
    ];

    /**
     * @var array<string, Customer|Supplier>
     */
    private array $memo = [];

    /**
     * @var array<string, int>
     */
    private array $categoryIds = [];

    public function __construct(private readonly CutoverBatchRecorder $recorder) {}

    public function customer(
        MigrationBatch $batch,
        CutoverCommitContext $context,
        string $code,
        ?string $name,
        int $branchId,
    ): Customer {
        $partner = $this->resolve(self::KIND_CUSTOMER, $batch, $context, $code, $name, $branchId);
        assert($partner instanceof Customer);

        return $partner;
    }

    public function supplier(
        MigrationBatch $batch,
        CutoverCommitContext $context,
        string $code,
        ?string $name,
        int $branchId,
    ): Supplier {
        $partner = $this->resolve(self::KIND_SUPPLIER, $batch, $context, $code, $name, $branchId);
        assert($partner instanceof Supplier);

        return $partner;
    }

    /**
     * Membuat pelanggan/pemasok dari baris master (atau penyediaan minimal) dan mencatatnya di batch.
     *
     * @param  array<string, mixed>  $attributes  name, branch_id wajib;
     *                                            email/phone/address/status/credit_limit/npwp_16 opsional
     */
    public function create(
        string $kind,
        MigrationBatch $batch,
        CutoverCommitContext $context,
        string $code,
        array $attributes,
        bool $provisioned = false,
    ): Customer|Supplier {
        $class = self::MODELS[$kind];

        $values = [
            'company_id' => $context->companyId,
            'branch_id' => $attributes['branch_id'],
            'category_id' => $this->categoryId($kind),
            'name' => $attributes['name'],
            'email' => $attributes['email'] ?? $this->placeholderEmail($kind, $code, $batch),
            'phone' => $attributes['phone'] ?? null,
            'address' => $attributes['address'] ?? '-',
            'status' => $attributes['status'] ?? 'active',
            'npwp_16' => $attributes['npwp_16'] ?? null,
        ];

        if ($kind === self::KIND_CUSTOMER) {
            $values['credit_limit'] = $attributes['credit_limit'] ?? '0.00';
        }

        $partner = $class::query()->create($values);

        $this->recorder->record($batch, $partner, $context->userId, metadata: [
            self::EXTERNAL_CODE_KEY => $code,
            'name' => $partner->name,
            'provisioned' => $provisioned,
        ]);

        return $this->memo[$this->memoKey($kind, $code)] = $partner;
    }

    private function resolve(
        string $kind,
        MigrationBatch $batch,
        CutoverCommitContext $context,
        string $code,
        ?string $name,
        int $branchId,
    ): Customer|Supplier {
        $key = $this->memoKey($kind, $code);

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $found = $this->findByTrail($kind, $context, $code) ?? $this->findByName($kind, $context, $name ?? $code);

        if ($found !== null) {
            return $this->memo[$key] = $found;
        }

        return $this->create($kind, $batch, $context, $code, [
            'name' => $name ?? $code,
            'branch_id' => $branchId,
        ], provisioned: true);
    }

    private function findByTrail(string $kind, CutoverCommitContext $context, string $code): Customer|Supplier|null
    {
        $class = self::MODELS[$kind];

        $recordIds = MigrationBatchRecord::query()
            ->where('company_id', $context->companyId)
            ->where('record_type', (new $class)->getMorphClass())
            ->where('metadata->' . self::EXTERNAL_CODE_KEY, $code)
            ->whereHas(
                'batch',
                fn (Builder $query) => $query->where('status', '!=', MigrationBatch::STATUS_ROLLED_BACK),
            )
            ->orderByDesc('id')
            ->pluck('record_id');

        if ($recordIds->isEmpty()) {
            return null;
        }

        return $class::query()->whereIn('id', $recordIds)->orderByDesc('id')->first();
    }

    private function findByName(string $kind, CutoverCommitContext $context, string $name): Customer|Supplier|null
    {
        $class = self::MODELS[$kind];

        /** @var Builder<Customer|Supplier> $query */
        $query = $class::query()->where('name', $name)->orderBy('id');
        CompanyQueryScope::apply($query, $context->companyId);

        return $query->first();
    }

    private function categoryId(string $kind): int
    {
        if (isset($this->categoryIds[$kind])) {
            return $this->categoryIds[$kind];
        }

        $categoryClass = $kind === self::KIND_CUSTOMER ? CustomerCategory::class : SupplierCategory::class;
        $existing = $categoryClass::query()->orderBy('id')->value('id');
        $id = $existing !== null
            ? (int) $existing
            : (int) $categoryClass::query()->create(['name' => __('data_migration.commit.default_category')])->getKey();

        return $this->categoryIds[$kind] = $id;
    }

    private function placeholderEmail(string $kind, string $code, MigrationBatch $batch): string
    {
        $slug = Str::slug($code) !== '' ? Str::slug($code) : 'x';

        return strtolower($kind . '-' . $slug . '-' . Str::substr((string) $batch->ulid, -8) . '@cutover.invalid');
    }

    private function memoKey(string $kind, string $code): string
    {
        return $kind . ':' . mb_strtolower($code);
    }
}

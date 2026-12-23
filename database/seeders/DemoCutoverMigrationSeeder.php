<?php

namespace Database\Seeders;

use App\Actions\DataMigration\StageMigrationBatchAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Models\MigrationBatch;
use App\Models\User;
use App\Services\DataMigration\CutoverCommitService;
use App\Services\DataMigration\CutoverDryRunReconciliationService;
use App\Services\DataMigration\CutoverRollbackService;
use App\Services\DataMigration\MigrationFileStorage;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\Operations\CompanyBootstrapService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Data demo Guided Cutover & Migration Wizard (T7A-PR5, #1606). OPSIONAL: TIDAK dipanggil oleh DatabaseSeeder.
 *
 * Jalankan manual: `./vendor/bin/sail artisan db:seed --class=DemoCutoverMigrationSeeder`.
 * DatabaseSeeder bawaan sengaja tetap satu perusahaan agar Entity Switcher tersembunyi otomatis
 * (`Company::count() === 1`) dan seluruh E2E/Pest single-company tetap deterministik; saldo GL tahun
 * fiskal berjalan milik perusahaan utama tidak disentuh sama sekali.
 *
 * Seluruh data hidup pada perusahaan sekunder PT Sinar Mitra Lestari (kode SML, dua cabang). Alurnya sama
 * dengan yang dilakukan pengguna: berkas CSV sumber ditulis ke disk privat, batch dibuat dan di-staging lewat
 * StageMigrationBatchAction, lalu dry-run, commit, dan rollback dijalankan oleh mesin yang sama dengan UI.
 * Batch menutup seluruh tahap alur kerja (kecuali `committing` yang hanya sesaat):
 *
 * - committed      master pelanggan & pemasok, lalu saldo awal buku besar + piutang + utang terbuka (satu set;
 *                  39900 = 0.00 di setiap cabang)
 * - rolled_back    unggahan pertama master pemasok yang di-commit lalu dibalik
 * - staged         master produk dengan satu baris tidak valid (penampil kesalahan validasi)
 * - dry_run_failed persediaan awal yang merujuk produk dan gudang yang belum dimigrasikan
 * - validated      saldo awal aset tetap + register aset tetap (siap di-commit)
 * - failed         unggahan pertama master produk (bentuk metadata sama dengan hasil kompensasi mesin commit)
 * - draft          master pelanggan cabang baru yang baru diunggah (siap dipetakan dan di-staging)
 *
 * Idempoten: setiap batch dikunci pada `metadata.demo_key`; seed ulang melanjutkan batch yang sudah ada
 * tanpa menggandakan baris. Nominal memakai string desimal. Seluruh nama adalah entitas fiktif netral.
 */
class DemoCutoverMigrationSeeder extends Seeder
{
    public const COMPANY_CODE = 'SML';

    public const COMPANY_NAME = 'PT Sinar Mitra Lestari';

    public const DEMO_KEY = 'demo_key';

    public const BRANCH_HQ = 'Kantor Pusat Cimahi';

    public const BRANCH_SIDOARJO = 'Cabang Sidoarjo';

    private const REQUIRED_ACCOUNTS = ['11110', '11200', '11300', '12100', '12200', '21100', '31000', '39900'];

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public function __construct(
        private readonly MigrationPresetRegistry $registry,
        private readonly StageMigrationBatchAction $stage,
        private readonly MigrationFileStorage $files,
        private readonly CutoverDryRunReconciliationService $dryRun,
        private readonly CutoverCommitService $commit,
        private readonly CutoverRollbackService $rollback,
        private readonly CompanyBootstrapService $bootstrap,
    ) {}

    public function run(): void
    {
        $this->ensurePrerequisites();

        $fiscalYear = FiscalYear::query()->orderBy('start_date')->get()->first(
            static fn (FiscalYear $year): bool => $year->isOpen(),
        );

        if ($fiscalYear === null || ! $this->hasRequiredAccounts()) {
            $this->command?->warn('DemoCutoverMigrationSeeder dilewati: butuh tahun fiskal terbuka dan COA aktif yang memuat akun 39900 beserta akun kontrol.');

            return;
        }

        $cutover = Carbon::parse($fiscalYear->start_date)->startOfDay();
        $company = $this->seedCompany();
        $adminId = User::query()->where('email', config('app.admin'))->value('id');

        $previousQueue = config('queue.default');
        config(['queue.default' => 'sync']);

        try {
            $this->seedBatches($company, $cutover, $adminId === null ? null : (int) $adminId);
        } finally {
            config(['queue.default' => $previousQueue]);
        }
    }

    private function ensurePrerequisites(): void
    {
        if (! CoaVersion::query()->where('status', 'active')->exists()) {
            $this->call(CoaSeeder::class);
        }

        $this->call(CurrencySeeder::class);
    }

    private function hasRequiredAccounts(): bool
    {
        $coa = CoaVersion::query()->where('status', 'active')->orderByDesc('id')->first();

        if ($coa === null) {
            return false;
        }

        return Account::query()
            ->where('coa_version_id', $coa->id)
            ->whereIn('code', self::REQUIRED_ACCOUNTS)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->count() === count(self::REQUIRED_ACCOUNTS);
    }

    private function seedCompany(): Company
    {
        $idr = Currency::query()->where('code', 'IDR')->firstOrFail();

        if (! $idr->is_active) {
            $idr->update(['is_active' => true]);
        }

        $company = Company::query()->updateOrCreate(
            ['code' => self::COMPANY_CODE],
            [
                'name' => self::COMPANY_NAME,
                'legal_name' => self::COMPANY_NAME,
                'is_pkp' => true,
                'base_currency_id' => $idr->id,
                'parent_company_id' => null,
                'ownership_percentage' => '100.00',
                'consolidation_method' => Company::CONSOLIDATION_FULL,
                'is_default' => false,
                'is_active' => true,
            ],
        );

        foreach ([self::BRANCH_HQ, self::BRANCH_SIDOARJO] as $name) {
            Branch::query()->firstOrCreate(['name' => $name, 'company_id' => $company->id]);
        }

        $this->bootstrap->provisionTaxRules($company);

        return $company;
    }

    private function seedBatches(Company $company, Carbon $cutover, ?int $userId): void
    {
        $asOf = $cutover->copy()->subDay();
        $asOfLabel = $asOf->day . ' ' . self::MONTHS[$asOf->month - 1] . ' ' . $asOf->year;
        $make = fn (string $key, string $name, string $source, string $entity, array $rows, bool $stage = true): MigrationBatch => $this->ensureBatch(
            $company, $cutover, $userId, $key, $name, $source, $entity, $rows, $stage,
        );

        $firstSuppliers = $make('suppliers-first-upload', 'Master Pemasok Unggahan Pertama', 'accurate', 'suppliers', $this->firstSupplierRows());
        $customers = $make('customers', 'Master Pelanggan Cutover ' . $cutover->year, 'accurate', 'customers', $this->customerRows());
        $suppliers = $make('suppliers', 'Master Pemasok Cutover ' . $cutover->year, 'accurate', 'suppliers', $this->supplierRows());

        $this->commitMaster($company, $userId, $firstSuppliers);

        if ($firstSuppliers->refresh()->status === MigrationBatch::STATUS_COMMITTED) {
            $this->rollback->rollback($company->id, $userId, [$firstSuppliers]);
        }

        $this->commitMaster($company, $userId, $customers);
        $this->commitMaster($company, $userId, $suppliers);

        $financial = [
            $make('gl-opening', 'Saldo Awal Buku Besar ' . $asOfLabel, 'accurate', 'gl_opening_balances', $this->glRows()),
            $make('ar-open', 'Piutang Usaha Terbuka ' . $asOfLabel, 'accurate', 'open_ar_invoices', $this->receivableRows($cutover)),
            $make('ap-open', 'Utang Usaha Terbuka ' . $asOfLabel, 'accurate', 'open_ap_bills', $this->payableRows($cutover)),
        ];

        $this->commitFinancialSet($company, $userId, $financial);

        $make('products', 'Master Produk Cutover ' . $cutover->year, 'jurnal', 'products', $this->productRows());

        $inventory = $make('inventory-open', 'Persediaan Awal Gudang Cimahi', 'odoo', 'opening_inventory', $this->inventoryRows());
        $this->reconcileStaged($company, $cutover, [$inventory]);

        $assetSet = [
            $make('gl-fixed-assets', 'Saldo Awal Aset Tetap ' . $asOfLabel, 'excel_standard', 'gl_opening_balances', $this->fixedAssetGlRows()),
            $make('fixed-assets', 'Register Aset Tetap ' . $asOfLabel, 'excel_standard', 'fixed_assets', $this->fixedAssetRows()),
        ];
        $this->reconcileStaged($company, $cutover, $assetSet);

        $this->markFailed($make('products-first-upload', 'Master Produk Unggahan Pertama', 'jurnal', 'products', $this->failedProductRows()));

        $make('customers-sidoarjo', 'Master Pelanggan Cabang Sidoarjo', 'excel_standard', 'customers', $this->branchCustomerRows(), false);
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    private function ensureBatch(
        Company $company,
        Carbon $cutover,
        ?int $userId,
        string $key,
        string $name,
        string $source,
        string $entity,
        array $rows,
        bool $stage,
    ): MigrationBatch {
        $existing = MigrationBatch::query()
            ->where('company_id', $company->id)
            ->where('metadata->' . self::DEMO_KEY, $key)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $headers = $this->headersFor($source, $entity, $rows);
        $contents = $this->csv($headers, $rows);
        $filename = $key . '.csv';
        $path = 'migration-cutover/demo/' . $filename;
        $disk = $this->files->diskName();

        $this->writeSource($disk, $path, $contents);

        $detected = array_values($headers);
        $autoMap = $this->registry->autoMapHeaders($detected, $source, $entity);

        $batch = MigrationBatch::query()->create([
            'company_id' => $company->id,
            'created_by' => $userId,
            'name' => $name,
            'status' => MigrationBatch::STATUS_DRAFT,
            'source_system' => $source,
            'entity_type' => $entity,
            'source_filename' => $filename,
            'source_path' => $path,
            'source_hash' => hash('sha256', $contents),
            'promoted_disk' => $disk,
            'column_mapping' => $autoMap['mapping'],
            'detected_headers' => $detected,
            'metadata' => [
                self::DEMO_KEY => $key,
                'cutover_date' => $cutover->toDateString(),
                'mime_type' => 'text/csv',
                'auto_map' => $autoMap,
            ],
        ]);

        return $stage ? $this->stage->execute($batch) : $batch;
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return array<string, string> field => judul kolom sumber
     */
    private function headersFor(string $source, string $entity, array $rows): array
    {
        $aliases = $this->registry->aliasesFor($source, $entity);
        $headers = [];

        foreach ($this->registry->canonicalFields($entity) as $field) {
            foreach ($rows as $row) {
                if (array_key_exists($field, $row)) {
                    $headers[$field] = $aliases[$field][0] ?? $field;

                    break;
                }
            }
        }

        return $headers;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<array<string, string>>  $rows
     */
    private function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'w+b');

        if ($handle === false) {
            throw new RuntimeException('Tidak dapat menyiapkan buffer CSV demo.');
        }

        fputcsv($handle, array_values($headers), ',', '"', '');

        foreach ($rows as $row) {
            fputcsv(
                $handle,
                array_map(static fn (string $field): string => (string) ($row[$field] ?? ''), array_keys($headers)),
                ',',
                '"',
                '',
            );
        }

        rewind($handle);
        $contents = (string) stream_get_contents($handle);
        fclose($handle);

        return $contents;
    }

    private function writeSource(string $disk, string $path, string $contents): void
    {
        if (! Storage::disk($disk)->put($path, $contents)) {
            throw new RuntimeException("Berkas sumber demo tidak dapat ditulis ke disk [{$disk}].");
        }
    }

    private function commitMaster(Company $company, ?int $userId, MigrationBatch $batch): void
    {
        if (! $batch->refresh()->isPreCommit()) {
            return;
        }

        $this->commit->commitMasterBatch($company->id, $userId, $batch);
        $this->assertStatus($batch, MigrationBatch::STATUS_COMMITTED);
    }

    /**
     * @param  list<MigrationBatch>  $batches
     */
    private function commitFinancialSet(Company $company, ?int $userId, array $batches): void
    {
        foreach ($batches as $batch) {
            if (! $batch->refresh()->isPreCommit()) {
                return;
            }
        }

        $this->commit->commitGroup(
            $company->id,
            $userId,
            array_map(static fn (MigrationBatch $batch): string => $batch->ulid, $batches),
            null,
        );

        foreach ($batches as $batch) {
            $this->assertStatus($batch, MigrationBatch::STATUS_COMMITTED);
        }
    }

    /**
     * Dry-run set batch finansial yang baru di-staging; hasilnya (validated atau dry_run_failed) disimpan mesin.
     *
     * @param  list<MigrationBatch>  $batches
     */
    private function reconcileStaged(Company $company, Carbon $cutover, array $batches): void
    {
        foreach ($batches as $batch) {
            if ($batch->refresh()->status !== MigrationBatch::STATUS_STAGED) {
                return;
            }
        }

        $this->dryRun->reconcile(
            $company->id,
            array_map(static fn (MigrationBatch $batch): string => $batch->ulid, $batches),
            $cutover->toDateString(),
        );
    }

    private function markFailed(MigrationBatch $batch): void
    {
        if ($batch->refresh()->status !== MigrationBatch::STATUS_STAGED) {
            return;
        }

        $metadata = is_array($batch->metadata) ? $batch->metadata : [];

        $batch->forceFill([
            'status' => MigrationBatch::STATUS_FAILED,
            'metadata' => [
                ...$metadata,
                'commit_failure' => [
                    'message' => __('data_migration.commit.invalid_row', [
                        'row' => 3,
                        'reason' => __('data_migration.dry_run.invalid_category_reference', ['name' => 'Kemasan Industri']),
                    ]),
                    'type' => 'Illuminate\Validation\ValidationException',
                    'at' => now()->toIso8601String(),
                    'compensated' => true,
                ],
            ],
        ])->save();
    }

    private function assertStatus(MigrationBatch $batch, string $status): void
    {
        if ($batch->refresh()->status !== $status) {
            throw new RuntimeException("Batch demo [{$batch->name}] seharusnya berstatus [{$status}] tetapi berstatus [{$batch->status}].");
        }
    }

    /**
     * @return list<array<string, string>>
     */
    private function customerRows(): array
    {
        $hq = self::BRANCH_HQ;
        $sda = self::BRANCH_SIDOARJO;

        return [
            ['customer_code' => 'CUST-0001', 'name' => 'PT Karya Mandiri Teknik', 'email' => 'keuangan@karyamandiriteknik.example.com', 'phone' => '022-6612034', 'address' => 'Jl. Industri Raya No. 21, Kawasan Industri Cimahi', 'city' => 'Cimahi', 'tax_id' => '0017600123450000', 'branch_code' => $hq, 'credit_limit' => '350000000', 'is_active' => '1'],
            ['customer_code' => 'CUST-0002', 'name' => 'CV Bintang Timur Abadi', 'email' => 'admin@bintangtimurabadi.example.com', 'phone' => '031-8967451', 'address' => 'Jl. Rungkut Industri III No. 8', 'city' => 'Sidoarjo', 'tax_id' => '0021500987650000', 'branch_code' => $hq, 'credit_limit' => '150000000', 'is_active' => '1'],
            ['customer_code' => 'CUST-0003', 'name' => 'PT Cahaya Utama Logistik', 'email' => 'ap@cahayautamalogistik.example.com', 'phone' => '022-5203318', 'address' => 'Jl. Soekarno-Hatta No. 415', 'city' => 'Bandung', 'tax_id' => '0033200456780000', 'branch_code' => $hq, 'credit_limit' => '400000000', 'is_active' => '1'],
            ['customer_code' => 'CUST-0004', 'name' => 'Toko Sumber Rejeki', 'email' => 'sumberrejeki.toko@example.com', 'phone' => '022-4234871', 'address' => 'Jl. Pasar Baru Barat No. 12', 'city' => 'Bandung', 'tax_id' => '', 'branch_code' => $hq, 'credit_limit' => '100000000', 'is_active' => '1'],
            ['customer_code' => 'CUST-0005', 'name' => 'PT Mitra Pangan Nusantara', 'email' => 'keuangan@mitrapangannusantara.example.com', 'phone' => '031-8551290', 'address' => 'Jl. Raya Waru No. 77', 'city' => 'Sidoarjo', 'tax_id' => '0044100321090000', 'branch_code' => $sda, 'credit_limit' => '300000000', 'is_active' => '1'],
            ['customer_code' => 'CUST-0006', 'name' => 'CV Samudra Jaya', 'email' => 'samudrajaya.cv@example.com', 'phone' => '031-8043316', 'address' => 'Jl. Ahmad Yani No. 190', 'city' => 'Surabaya', 'tax_id' => '', 'branch_code' => $sda, 'credit_limit' => '120000000', 'is_active' => '1'],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function supplierRows(): array
    {
        $hq = self::BRANCH_HQ;
        $sda = self::BRANCH_SIDOARJO;

        return [
            ['supplier_code' => 'SUP-0001', 'name' => 'PT Baja Konstruksi Perkasa', 'email' => 'penjualan@bajakonstruksiperkasa.example.com', 'phone' => '021-4602715', 'address' => 'Jl. Raya Bekasi Km 28', 'city' => 'Bekasi', 'tax_id' => '0055300789010000', 'branch_code' => $hq, 'is_active' => '1'],
            ['supplier_code' => 'SUP-0002', 'name' => 'CV Kemasan Sejahtera', 'email' => 'order@kemasansejahtera.example.com', 'phone' => '022-5409921', 'address' => 'Jl. Rancaekek Industri No. 5', 'city' => 'Bandung', 'tax_id' => '0066400654320000', 'branch_code' => $hq, 'is_active' => '1'],
            ['supplier_code' => 'SUP-0003', 'name' => 'PT Energi Prima Utama', 'email' => 'tagihan@energiprimautama.example.com', 'phone' => '021-5207733', 'address' => 'Jl. Gatot Subroto Kav. 17', 'city' => 'Jakarta', 'tax_id' => '0077500321980000', 'branch_code' => $hq, 'is_active' => '1'],
            ['supplier_code' => 'SUP-0004', 'name' => 'PT Distribusi Bahan Kimia', 'email' => 'penagihan@distribusibahankimia.example.com', 'phone' => '031-8712045', 'address' => 'Jl. Margomulyo Indah Blok C-9', 'city' => 'Surabaya', 'tax_id' => '0088600147850000', 'branch_code' => $sda, 'is_active' => '1'],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function firstSupplierRows(): array
    {
        return [
            ['supplier_code' => 'SUP-0101', 'name' => 'PT Logam Persada Mulia', 'email' => 'sales@logampersadamulia.example.com', 'phone' => '021-8892214', 'address' => 'Jl. Raya Cibitung No. 33', 'city' => 'Bekasi', 'branch_code' => self::BRANCH_HQ, 'is_active' => '1'],
            ['supplier_code' => 'SUP-0102', 'name' => 'UD Karton Berkah Jaya', 'email' => 'kartonberkahjaya.ud@example.com', 'phone' => '031-7743302', 'address' => 'Jl. Krian Industri No. 4', 'city' => 'Sidoarjo', 'branch_code' => self::BRANCH_SIDOARJO, 'is_active' => '1'],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function glRows(): array
    {
        $hq = self::BRANCH_HQ;
        $sda = self::BRANCH_SIDOARJO;
        $row = static fn (string $code, string $name, string $debit, string $credit, string $branch): array => [
            'account_code' => $code, 'account_name' => $name, 'debit' => $debit, 'credit' => $credit, 'branch_code' => $branch, 'currency_code' => 'IDR',
        ];

        return [
            $row('11110', 'Kas dan Bank', '1250000000.00', '0.00', $hq),
            $row('11200', 'Piutang Usaha', '684500000.00', '0.00', $hq),
            $row('21100', 'Utang Usaha', '0.00', '412750000.00', $hq),
            $row('31000', 'Modal dan Saldo Laba', '0.00', '1521750000.00', $hq),
            $row('11110', 'Kas dan Bank', '480000000.00', '0.00', $sda),
            $row('11200', 'Piutang Usaha', '295300000.00', '0.00', $sda),
            $row('21100', 'Utang Usaha', '0.00', '188400000.00', $sda),
            $row('31000', 'Modal dan Saldo Laba', '0.00', '586900000.00', $sda),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function receivableRows(Carbon $cutover): array
    {
        $hq = self::BRANCH_HQ;
        $sda = self::BRANCH_SIDOARJO;
        $row = fn (int $sequence, int $daysBefore, string $code, string $customer, string $amount, string $branch, string $description): array => $this->openDocument(
            'SI', 'invoice_number', 'invoice_date', 'customer_code', 'customer_name', $cutover, $sequence, $daysBefore, $code, $customer, $amount, $branch, $description,
        );

        return [
            $row(412, 44, 'CUST-0001', 'PT Karya Mandiri Teknik', '185000000.00', $hq, 'Penjualan baja ringan C75 proyek gudang'),
            $row(437, 33, 'CUST-0002', 'CV Bintang Timur Abadi', '97250000.00', $hq, 'Penjualan plat besi 3 mm'),
            $row(455, 24, 'CUST-0003', 'PT Cahaya Utama Logistik', '214750000.00', $hq, 'Penjualan kemasan karton double wall'),
            $row(468, 17, 'CUST-0004', 'Toko Sumber Rejeki', '62500000.00', $hq, 'Penjualan lakban industri'),
            $row(481, 10, 'CUST-0001', 'PT Karya Mandiri Teknik', '125000000.00', $hq, 'Penjualan baja ringan C75 tahap kedua'),
            $row(201, 29, 'CUST-0005', 'PT Mitra Pangan Nusantara', '158300000.00', $sda, 'Penjualan kemasan makanan'),
            $row(214, 15, 'CUST-0006', 'CV Samudra Jaya', '87000000.00', $sda, 'Penjualan lakban dan karton'),
            $row(219, 8, 'CUST-0003', 'PT Cahaya Utama Logistik', '50000000.00', $sda, 'Penjualan karton double wall cabang'),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function payableRows(Carbon $cutover): array
    {
        $hq = self::BRANCH_HQ;
        $sda = self::BRANCH_SIDOARJO;
        $row = fn (int $sequence, int $daysBefore, string $code, string $supplier, string $amount, string $branch, string $description): array => $this->openDocument(
            'PI', 'bill_number', 'bill_date', 'supplier_code', 'supplier_name', $cutover, $sequence, $daysBefore, $code, $supplier, $amount, $branch, $description,
        );

        return [
            $row(1182, 38, 'SUP-0001', 'PT Baja Konstruksi Perkasa', '168000000.00', $hq, 'Pembelian baja ringan'),
            $row(1197, 27, 'SUP-0002', 'CV Kemasan Sejahtera', '74250000.00', $hq, 'Pembelian karton double wall'),
            $row(1204, 13, 'SUP-0003', 'PT Energi Prima Utama', '120500000.00', $hq, 'Pembelian bahan bakar industri'),
            $row(1211, 5, 'SUP-0002', 'CV Kemasan Sejahtera', '50000000.00', $hq, 'Pembelian lakban dan kemasan'),
            $row(733, 22, 'SUP-0004', 'PT Distribusi Bahan Kimia', '133400000.00', $sda, 'Pembelian bahan pembantu'),
            $row(741, 11, 'SUP-0001', 'PT Baja Konstruksi Perkasa', '55000000.00', $sda, 'Pembelian plat besi'),
        ];
    }

    /**
     * Dokumen terbuka bergaya nomor sumber (`SI.2025.11.00412`): total = sisa tagihan, rupiah tanpa selisih kurs.
     *
     * @return array<string, string>
     */
    private function openDocument(
        string $prefix,
        string $numberField,
        string $dateField,
        string $partnerCodeField,
        string $partnerNameField,
        Carbon $cutover,
        int $sequence,
        int $daysBefore,
        string $partnerCode,
        string $partnerName,
        string $amount,
        string $branch,
        string $description,
    ): array {
        $date = $cutover->copy()->subDays($daysBefore);

        return [
            $numberField => sprintf('%s.%s.%s.%05d', $prefix, $date->format('Y'), $date->format('m'), $sequence),
            $partnerCodeField => $partnerCode,
            $partnerNameField => $partnerName,
            $dateField => $date->toDateString(),
            'due_date' => $date->copy()->addDays(30)->toDateString(),
            'total_amount' => $amount,
            'outstanding_amount' => $amount,
            'currency_code' => 'IDR',
            'exchange_rate' => '1',
            'branch_code' => $branch,
            'description' => $description,
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function productRows(): array
    {
        $row = static fn (string $code, string $name, string $category, string $unit, string $barcode, string $cost, string $price): array => [
            'product_code' => $code, 'name' => $name, 'category_name' => $category, 'unit_name' => $unit, 'barcode' => $barcode,
            'cost_price' => $cost, 'selling_price' => $price, 'tax_rate' => '11', 'is_active' => '1', 'branch_code' => self::BRANCH_HQ,
        ];

        return [
            $row('BRG-0101', 'Baja Ringan C75 (6 m)', 'Bahan Baku', 'Batang', '8993456010101', '118500', '142000'),
            $row('BRG-0102', 'Plat Besi 3 mm (1,2 x 2,4 m)', 'Bahan Baku', 'Lembar', '8993456010202', '392000', '455000'),
            $row('BRG-0103', 'Karton Double Wall 40x30x25', 'Kemasan', 'Pcs', '8993456010303', '5400', '7200'),
            $row('BRG-0104', 'Lakban Industri 48 mm x 100 m', 'Kemasan', 'Roll', '8993456010404', '21500', '28500'),
            $row('BRG-0105', 'Pelumas Mesin Industri 20 L', 'Bahan Pembantu', 'Jerigen', '8993456010505', '685000', '790000'),
            $row('BRG-0106', '', 'Bahan Pembantu', 'Kaleng', '8993456010606', '48500', '62000'),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function failedProductRows(): array
    {
        $row = static fn (string $code, string $name, string $category, string $unit, string $cost, string $price): array => [
            'product_code' => $code, 'name' => $name, 'category_name' => $category, 'unit_name' => $unit,
            'cost_price' => $cost, 'selling_price' => $price, 'is_active' => '1', 'branch_code' => self::BRANCH_HQ,
        ];

        return [
            $row('BRG-0201', 'Palet Kayu Standar 110x110', 'Kemasan Industri', 'Pcs', '72000', '95000'),
            $row('BRG-0202', 'Strapping Band PP 15 mm', 'Kemasan Industri', 'Roll', '134000', '168000'),
            $row('BRG-0203', 'Stretch Film 500 mm', 'Kemasan Industri', 'Roll', '88500', '112000'),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function inventoryRows(): array
    {
        $row = static fn (string $product, string $warehouse, string $quantity, string $cost, string $branch): array => [
            'product_code' => $product, 'warehouse_code' => $warehouse, 'quantity' => $quantity, 'unit_cost' => $cost, 'branch_code' => $branch,
        ];

        return [
            $row('BRG-0101', 'GD-CMH-01', '640', '118500', self::BRANCH_HQ),
            $row('BRG-0102', 'GD-CMH-01', '85', '392000', self::BRANCH_HQ),
            $row('BRG-0103', 'GD-CMH-01', '12000', '5400', self::BRANCH_HQ),
            $row('BRG-0104', 'GD-SDA-01', '950', '21500', self::BRANCH_SIDOARJO),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function fixedAssetGlRows(): array
    {
        $row = static fn (string $code, string $name, string $debit, string $credit): array => [
            'account_code' => $code, 'account_name' => $name, 'debit' => $debit, 'credit' => $credit, 'branch_code' => self::BRANCH_HQ,
        ];

        return [
            $row('12100', 'Mesin dan Peralatan', '960000000.00', '0.00'),
            $row('12200', 'Akumulasi Penyusutan Mesin dan Peralatan', '0.00', '300781250.00'),
            $row('31000', 'Modal dan Saldo Laba', '0.00', '659218750.00'),
        ];
    }

    /**
     * Penyusutan garis lurus sampai akhir tahun sebelum cutover; total biaya 960.000.000 dan akumulasi 300.781.250.
     *
     * @return list<array<string, string>>
     */
    private function fixedAssetRows(): array
    {
        $row = static fn (string $code, string $name, string $category, string $acquired, string $cost, string $accumulated, string $life, string $location): array => [
            'asset_code' => $code, 'name' => $name, 'category_name' => $category, 'acquisition_date' => $acquired,
            'acquisition_cost' => $cost, 'accumulated_depreciation' => $accumulated, 'useful_life_months' => $life,
            'salvage_value' => '0.00', 'branch_code' => self::BRANCH_HQ, 'location' => $location, 'status' => 'active',
        ];

        return [
            $row('AT-2023-014', 'Mesin Pengemas Vakum Otomatis', 'Mesin Produksi', '2023-03-15', '540000000.00', '185625000.00', '96', 'Lantai Produksi 1'),
            $row('AT-2024-007', 'Forklift Elektrik 3 Ton', 'Peralatan Gudang', '2024-07-01', '285000000.00', '50468750.00', '96', 'Gudang Utama'),
            $row('AT-2024-002', 'Server dan Perangkat Jaringan', 'Peralatan Kantor', '2024-01-10', '135000000.00', '64687500.00', '48', 'Ruang Server Lantai 2'),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function branchCustomerRows(): array
    {
        $sda = self::BRANCH_SIDOARJO;

        return [
            ['customer_code' => 'CUST-0201', 'name' => 'PT Prima Kemasan Industri', 'email' => 'keuangan@primakemasanindustri.example.com', 'phone' => '031-8664410', 'address' => 'Jl. Raya Gedangan No. 52', 'city' => 'Sidoarjo', 'branch_code' => $sda, 'credit_limit' => '200000000', 'is_active' => '1'],
            ['customer_code' => 'CUST-0202', 'name' => 'CV Arta Logam Sentosa', 'email' => 'artalogamsentosa.cv@example.com', 'phone' => '031-8921175', 'address' => 'Jl. Tambak Sawah No. 9', 'city' => 'Sidoarjo', 'branch_code' => $sda, 'credit_limit' => '90000000', 'is_active' => '1'],
            ['customer_code' => 'CUST-0203', 'name' => 'Toko Bangunan Makmur Abadi', 'email' => 'makmurabadi.tb@example.com', 'phone' => '031-8052263', 'address' => 'Jl. Bypass Krian No. 118', 'city' => 'Sidoarjo', 'branch_code' => $sda, 'credit_limit' => '60000000', 'is_active' => '1'],
        ];
    }
}

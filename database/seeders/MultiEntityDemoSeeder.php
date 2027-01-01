<?php

namespace Database\Seeders;

use App\Actions\Consolidation\RecomputeConsolidationAction;
use App\Actions\Consolidation\RunConsolidationAction;
use App\Actions\Intercompany\PostIntercompanyTransactionAction;
use App\Actions\Intercompany\ReverseIntercompanyTransactionAction;
use App\Actions\Intercompany\SaveIntercompanyTransactionAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\IntercompanyEliminationRule;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Operations\CompanyBootstrapService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data demo grup multi-entitas (T4D-PR9, #1116). OPSIONAL: TIDAK dipanggil oleh DatabaseSeeder.
 *
 * Jalankan manual: `./vendor/bin/sail artisan db:seed --class=MultiEntityDemoSeeder`.
 * DatabaseSeeder bawaan sengaja tetap satu perusahaan agar Entity Switcher tersembunyi otomatis
 * (`Company::count() === 1`) dan seluruh E2E/Pest single-company tetap deterministik.
 *
 * Grup demo (terpisah dari perusahaan bawaan, tidak mengubah data yang sudah ada):
 * - NDS  PT Nusantara Distribusi Sejahtera   induk, IDR
 * - NLM  PT Nusantara Logistik Mandiri       anak 80%, IDR
 * - NTP  Nusantara Trading Pte. Ltd.         anak 100%, mata uang fungsional SGD
 *
 * Isi: cabang, kurs komersial PSAK 10 (SGD ke IDR), jurnal operasional per entitas, sembilan
 * transaksi antar perusahaan (empat diposting sebagai jurnal cermin, sisanya draf, menunggu
 * persetujuan, disetujui, dibalik, dan dibatalkan), aturan eliminasi, satu eliminasi manual, dan tiga
 * run konsolidasi (31 Mar `locked`, 31 Mei `draft`, 30 Jun `completed`) dengan snapshot kurs yang
 * dibekukan (run 30 Jun: persamaan neraca seimbang, termasuk NCI 34000).
 *
 * Kelengkapan tahap (#1163): sembilan transaksi antar perusahaan mencakup draft, pending_approval, approved, posted,
 * reversed, dan cancelled (transaksi approved/reversed/cancelled bertanggal Juli 2026, setelah tanggal as-of run
 * Juni, sehingga rekonsiliasi dan angka konsolidasi Juni tidak berubah); tiga run konsolidasi: Q1 `locked`
 * (31 Mar), Mei `draft` (31 Mei), dan Juni `completed` (30 Jun, run terbaru dan satu-satunya yang punya eliminasi manual).
 *
 * Idempoten: setiap objek dikunci pada kunci alami (kode perusahaan, referensi dokumen/jurnal,
 * kombinasi kurs, nomor run), sehingga seed ulang tidak menggandakan data maupun menghabiskan
 * nomor urut. Nominal memakai string desimal (tanpa float). Tidak ada merek atau nama korporat
 * nyata: seluruh nama adalah entitas fiktif netral.
 */
class MultiEntityDemoSeeder extends Seeder
{
    public const DEMO_YEAR = 2026;

    private const AS_OF_DATE = '2026-06-30';

    /** Run pelengkap tahap: as_of lebih awal dari run Juni agar run Juni tetap yang terbaru. */
    private const LOCKED_AS_OF_DATE = '2026-03-31';

    private const DRAFT_AS_OF_DATE = '2026-05-31';

    private const REQUIRED_ACCOUNTS = ['11110', '11200', '11300', '12100', '21100', '31000', '41000', '51000', '52000', '11900', '21900', '41950', '51950'];

    /** @var array<string, Company> */
    private array $companies = [];

    /** @var array<string, Branch> */
    private array $branches = [];

    public function __construct(
        private readonly CreateJournalEntryAction $journals,
        private readonly SaveIntercompanyTransactionAction $saveTransaction,
        private readonly PostIntercompanyTransactionAction $postTransaction,
        private readonly ReverseIntercompanyTransactionAction $reverseTransaction,
        private readonly RunConsolidationAction $runConsolidation,
        private readonly RecomputeConsolidationAction $recompute,
        private readonly CompanyBootstrapService $bootstrap,
    ) {}

    public function run(): void
    {
        $this->ensurePrerequisites();

        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', self::DEMO_YEAR . '-01-01')
            ->where('end_date', '>=', self::DEMO_YEAR . '-12-31')
            ->first();
        $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->first();

        if ($fiscalYear === null || $coa === null || ! $this->hasRequiredAccounts()) {
            $this->command?->warn('MultiEntityDemoSeeder dilewati: tahun fiskal ' . self::DEMO_YEAR . ' harus tersedia dan COA 2026 harus memuat akun konsolidasi.');

            return;
        }

        // Bila DatabaseSeeder sudah menutup FY 2026 pada pergantian tahun (>= 2027),
        // buka sementara FY 2026 + COA 2026 untuk entitas grup demo terpisah lalu pulihkan.
        $originalFiscalYearStatus = $fiscalYear->status;
        $originalCoaStatus = $coa->status;

        if ($originalFiscalYearStatus !== 'open') {
            $fiscalYear->update(['status' => 'open']);
        }

        if ($originalCoaStatus !== 'active') {
            $coa->update(['status' => 'active']);
        }

        try {
            $currencies = $this->seedCurrencies();
            $this->seedCompanies($currencies);
            $this->seedExchangeRates();
            $this->seedOperationalJournals();
            $this->seedIntercompanyTransactions($currencies);
            $this->seedEliminationRules();

            // Urutan kronologis: ConsolidationController::index mengurutkan created_at DESC, id DESC, sehingga
            // run Juni (completed) dibuat paling akhir agar menjadi run default yang terbuka di UI.
            $this->seedConsolidationRun($fiscalYear, $currencies['IDR'], self::LOCKED_AS_OF_DATE, 'Konsolidasi grup triwulan I 2026', ConsolidationRun::STATUS_LOCKED);
            $this->seedConsolidationRun($fiscalYear, $currencies['IDR'], self::DRAFT_AS_OF_DATE, 'Simulasi konsolidasi grup posisi akhir Mei 2026', ConsolidationRun::STATUS_DRAFT);

            $run = $this->seedConsolidationRun($fiscalYear, $currencies['IDR'], self::AS_OF_DATE, 'Konsolidasi grup semester I 2026');
            $this->seedManualElimination($run);
        } finally {
            if ($fiscalYear->fresh()?->status !== $originalFiscalYearStatus) {
                $fiscalYear->update(['status' => $originalFiscalYearStatus]);
            }

            if ($coa->fresh()?->status !== $originalCoaStatus) {
                $coa->update(['status' => $originalCoaStatus]);
            }
        }
    }

    private function ensurePrerequisites(): void
    {
        if (! CoaVersion::query()->where('name', 'COA 2026 Enhanced')->exists()) {
            $this->call(CoaSeeder::class);
        }
    }

    private function hasRequiredAccounts(): bool
    {
        $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->first();

        if ($coa === null) {
            return false;
        }

        return Account::query()
            ->where('coa_version_id', $coa->id)
            ->whereIn('code', self::REQUIRED_ACCOUNTS)
            ->count() === count(self::REQUIRED_ACCOUNTS);
    }

    /**
     * IDR dan SGD harus aktif agar dapat dipakai dokumen; nilai identitas lain tidak diubah.
     *
     * @return array<string, Currency>
     */
    private function seedCurrencies(): array
    {
        $this->call(CurrencySeeder::class);

        $currencies = [];

        foreach (['IDR', 'SGD'] as $code) {
            $currency = Currency::query()->where('code', $code)->firstOrFail();

            if (! $currency->is_active) {
                $currency->update(['is_active' => true]);
            }

            $currencies[$code] = $currency;
        }

        return $currencies;
    }

    /**
     * @param  array<string, Currency>  $currencies
     */
    private function seedCompanies(array $currencies): void
    {
        $definitions = [
            'NDS' => [
                'name' => 'PT Nusantara Distribusi Sejahtera',
                'legal_name' => 'PT Nusantara Distribusi Sejahtera',
                'is_pkp' => true,
                'currency' => 'IDR',
                'parent' => null,
                'ownership' => '100.00',
                'acquisition_date' => null,
                'acquisition_rate' => null,
                'branches' => ['Kantor Pusat Jakarta', 'Gudang Cikarang'],
            ],
            'NLM' => [
                'name' => 'PT Nusantara Logistik Mandiri',
                'legal_name' => 'PT Nusantara Logistik Mandiri',
                'is_pkp' => true,
                'currency' => 'IDR',
                'parent' => 'NDS',
                'ownership' => '80.00',
                'acquisition_date' => '2025-07-01',
                'acquisition_rate' => null,
                'branches' => ['Kantor Pusat Surabaya', 'Depo Semarang'],
            ],
            'NTP' => [
                'name' => 'Nusantara Trading Pte. Ltd.',
                'legal_name' => 'Nusantara Trading Pte. Ltd.',
                'is_pkp' => false,
                'currency' => 'SGD',
                'parent' => 'NDS',
                'ownership' => '100.00',
                'acquisition_date' => '2025-10-01',
                'acquisition_rate' => '11500.000000',
                'branches' => ['Kantor Pusat Singapura'],
            ],
        ];

        foreach ($definitions as $code => $definition) {
            $company = Company::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $definition['name'],
                    'legal_name' => $definition['legal_name'],
                    'is_pkp' => $definition['is_pkp'],
                    'base_currency_id' => $currencies[$definition['currency']]->id,
                    'parent_company_id' => $definition['parent'] === null ? null : $this->companies[$definition['parent']]->id,
                    'ownership_percentage' => $definition['ownership'],
                    'consolidation_method' => Company::CONSOLIDATION_FULL,
                    'acquisition_date' => $definition['acquisition_date'],
                    'acquisition_exchange_rate' => $definition['acquisition_rate'],
                    'is_default' => false,
                    'is_active' => true,
                ],
            );

            $this->companies[$code] = $company;
            $this->bootstrap->provisionTaxRules($company);

            foreach ($definition['branches'] as $index => $branchName) {
                $branch = Branch::query()->firstOrCreate(
                    ['name' => $branchName, 'company_id' => $company->id],
                );

                $this->branches[$code . ':' . $index] = $branch;
            }
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $lines  [kode akun, 'D'|'C', nominal]
     * @param  array<string, Account>  $accounts
     * @return list<array<string, mixed>>
     */
    private function mapJournalLines(array $lines, array $accounts, int $branchId, string $memo): array
    {
        return array_map(fn (array $line): array => [
            'account_id' => $accounts[$line[0]]->id,
            'branch_id' => $branchId,
            'debit' => $line[1] === 'D' ? $line[2] : '0.00',
            'credit' => $line[1] === 'C' ? $line[2] : '0.00',
            'memo' => $memo,
        ], $lines);
    }

    /**
     * Kurs komersial PSAK 10 global (company_id null) agar terbaca oleh seluruh entitas.
     */
    private function seedExchangeRates(): void
    {
        $rates = [
            'SGD' => ['2026-01-01' => '11650.000000', '2026-03-31' => '11820.000000', '2026-05-01' => '11900.000000', '2026-06-30' => '12050.000000'],
        ];

        foreach ($rates as $from => $byDate) {
            foreach ($byDate as $effectiveFrom => $rate) {
                ExchangeRate::query()->updateOrCreate(
                    [
                        'company_id' => null,
                        'branch_id' => null,
                        'from_currency' => $from,
                        'to_currency' => 'IDR',
                        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
                        'effective_from' => $effectiveFrom,
                    ],
                    ['rate' => $rate, 'effective_to' => null, 'source' => 'Kurs Tengah Bank Indonesia'],
                );
            }
        }
    }

    private function seedOperationalJournals(): void
    {
        $definitions = [
            'NDS' => [
                ['2026-01-05', 'Setoran modal pemegang saham', [['11110', 'D', '5000000000.00'], ['31000', 'C', '5000000000.00']]],
                ['2026-01-20', 'Pembelian peralatan gudang', [['12100', 'D', '600000000.00'], ['11110', 'C', '600000000.00']]],
                ['2026-02-10', 'Pembelian persediaan barang dagang', [['11300', 'D', '1500000000.00'], ['21100', 'C', '1500000000.00']]],
                ['2026-03-05', 'Penjualan barang dagang ke pelanggan', [['11200', 'D', '1800000000.00'], ['41000', 'C', '1800000000.00']]],
                ['2026-03-05', 'Harga pokok penjualan triwulan I', [['51000', 'D', '1100000000.00'], ['11300', 'C', '1100000000.00']]],
                ['2026-04-02', 'Penerimaan pelunasan piutang pelanggan', [['11110', 'D', '1300000000.00'], ['11200', 'C', '1300000000.00']]],
                ['2026-04-15', 'Pelunasan utang pemasok', [['21100', 'D', '1000000000.00'], ['11110', 'C', '1000000000.00']]],
                ['2026-05-30', 'Beban operasional Mei', [['52000', 'D', '260000000.00'], ['11110', 'C', '260000000.00']]],
            ],
            'NLM' => [
                ['2026-01-12', 'Setoran modal pemegang saham', [['11110', 'D', '2000000000.00'], ['31000', 'C', '2000000000.00']]],
                ['2026-02-01', 'Pembelian armada angkut', [['12100', 'D', '750000000.00'], ['11110', 'C', '750000000.00']]],
                ['2026-03-10', 'Pendapatan jasa pengiriman triwulan I', [['11110', 'D', '1200000000.00'], ['41000', 'C', '1200000000.00']]],
                ['2026-04-05', 'Beban operasional April', [['52000', 'D', '540000000.00'], ['11110', 'C', '540000000.00']]],
                ['2026-05-10', 'Beban bahan bakar dan tol', [['51000', 'D', '380000000.00'], ['21100', 'C', '380000000.00']]],
            ],
            'NTP' => [
                ['2026-01-08', 'Setoran modal pemegang saham', [['11110', 'D', '800000.00'], ['31000', 'C', '800000.00']]],
                ['2026-03-12', 'Penjualan perdagangan ekspor', [['11200', 'D', '450000.00'], ['41000', 'C', '450000.00']]],
                ['2026-03-12', 'Harga pokok penjualan triwulan I', [['51000', 'D', '270000.00'], ['21100', 'C', '270000.00']]],
                ['2026-04-20', 'Penerimaan pelunasan piutang pelanggan', [['11110', 'D', '300000.00'], ['11200', 'C', '300000.00']]],
                ['2026-05-25', 'Beban operasional Mei', [['52000', 'D', '85000.00'], ['11110', 'C', '85000.00']]],
            ],
        ];

        foreach ($definitions as $companyCode => $entries) {
            $company = $this->companies[$companyCode];
            $branch = $this->branches[$companyCode . ':0'];
            $accounts = $this->accountMap();

            foreach ($entries as $index => [$date, $description, $lines]) {
                $reference = sprintf('JU-%s-%s-%03d', $companyCode, self::DEMO_YEAR, $index + 1);

                if (JournalEntry::query()->where('company_id', $company->id)->where('reference', $reference)->exists()) {
                    continue;
                }

                $this->journals->execute([
                    'entry_date' => $date,
                    'reference' => $reference,
                    'description' => $description,
                    'status' => 'posted',
                    'journal_type' => 'general',
                    'branch_id' => $branch->id,
                    'company_id' => $company->id,
                    'lines' => $this->mapJournalLines($lines, $accounts, $branch->id, $description),
                ]);
            }
        }
    }

    /**
     * @param  array<string, Currency>  $currencies
     */
    private function seedIntercompanyTransactions(array $currencies): void
    {
        $transactions = [
            ['ref' => 'ICT-NDS-NLM-001', 'from' => 'NDS', 'to' => 'NLM', 'type' => 'sale', 'date' => '2026-03-15', 'currency' => 'IDR', 'amount' => '250000000.00', 'status' => 'posted', 'description' => 'Penjualan barang dagang ke entitas logistik'],
            ['ref' => 'ICT-NLM-NDS-001', 'from' => 'NLM', 'to' => 'NDS', 'type' => 'recharge', 'date' => '2026-04-20', 'currency' => 'IDR', 'amount' => '75000000.00', 'status' => 'posted', 'description' => 'Penagihan ulang jasa pengiriman distribusi'],
            ['ref' => 'ICT-NDS-NTP-001', 'from' => 'NDS', 'to' => 'NTP', 'type' => 'sale', 'date' => '2026-05-10', 'currency' => 'SGD', 'amount' => '50000.00', 'status' => 'posted', 'description' => 'Penjualan barang dagang ke entitas perdagangan Singapura'],
            ['ref' => 'ICT-NTP-NDS-001', 'from' => 'NTP', 'to' => 'NDS', 'type' => 'recharge', 'date' => '2026-06-12', 'currency' => 'SGD', 'amount' => '8000.00', 'status' => 'posted', 'description' => 'Penagihan ulang biaya pemasaran regional'],
            ['ref' => 'ICT-NDS-NLM-002', 'from' => 'NDS', 'to' => 'NLM', 'type' => 'sale', 'date' => '2026-07-08', 'currency' => 'IDR', 'amount' => '120000000.00', 'status' => 'draft', 'description' => 'Penjualan suku cadang armada'],
            ['ref' => 'ICT-NDS-NTP-002', 'from' => 'NDS', 'to' => 'NTP', 'type' => 'sale', 'date' => '2026-07-15', 'currency' => 'SGD', 'amount' => '30000.00', 'status' => 'pending_approval', 'description' => 'Penjualan lanjutan barang dagang triwulan III'],
            ['ref' => 'ICT-NDS-NLM-003', 'from' => 'NDS', 'to' => 'NLM', 'type' => 'sale', 'date' => '2026-07-27', 'currency' => 'IDR', 'amount' => '90000000.00', 'status' => 'approved', 'description' => 'Penjualan persediaan suku cadang tambahan'],
            ['ref' => 'ICT-NDS-NLM-004', 'from' => 'NDS', 'to' => 'NLM', 'type' => 'sale', 'date' => '2026-07-20', 'reversal_date' => '2026-07-28', 'currency' => 'IDR', 'amount' => '40000000.00', 'status' => 'reversed', 'description' => 'Penjualan barang dagang dengan nominal penagihan keliru'],
            ['ref' => 'ICT-NLM-NDS-002', 'from' => 'NLM', 'to' => 'NDS', 'type' => 'recharge', 'date' => '2026-07-22', 'currency' => 'IDR', 'amount' => '15000000.00', 'status' => 'cancelled', 'description' => 'Penagihan ulang biaya sewa gudang bersama'],
        ];

        foreach ($transactions as $definition) {
            if (IntercompanyTransaction::query()->where('reference', $definition['ref'])->exists()) {
                continue;
            }

            DB::transaction(function () use ($definition, $currencies): void {
                $this->createTransaction($definition, $currencies);
            });
        }
    }

    /**
     * @param  array<string, string>  $definition
     * @param  array<string, Currency>  $currencies
     */
    private function createTransaction(array $definition, array $currencies): void
    {
        $transaction = $this->saveTransaction->create([
            'source_company_id' => $this->companies[$definition['from']]->id,
            'target_company_id' => $this->companies[$definition['to']]->id,
            'source_branch_id' => $this->branches[$definition['from'] . ':0']->id,
            'target_branch_id' => $this->branches[$definition['to'] . ':0']->id,
            'transaction_type' => $definition['type'],
            'transaction_date' => $definition['date'],
            'currency_id' => $currencies[$definition['currency']]->id,
            'amount' => $definition['amount'],
            'description' => $definition['description'],
            'reference' => $definition['ref'],
        ]);

        match ($definition['status']) {
            'pending_approval' => $transaction->update([
                'status' => IntercompanyTransaction::STATUS_PENDING_APPROVAL,
                // Pengaju/pembuat dikosongkan: dokumen demo ini milik sistem, sehingga admin tetap dapat
                // menyetujuinya tanpa terkena SoD (approval.self_approval_forbidden) saat seeder berjalan in-process.
                'created_by' => null,
                'submitted_by' => null,
                'submitted_at' => now(),
            ]),
            'cancelled' => $transaction->update(['status' => IntercompanyTransaction::STATUS_CANCELLED]),
            'approved' => $this->approve($transaction),
            'posted' => $this->postTransaction->execute($this->approve($transaction)),
            'reversed' => $this->reverseTransaction->execute(
                $this->postTransaction->execute($this->approve($transaction)),
                $definition['reversal_date'] ?? $definition['date'],
                'Nominal penagihan keliru, dibalik lalu diterbitkan ulang',
            ),
            default => null,
        };
    }

    private function approve(IntercompanyTransaction $transaction): IntercompanyTransaction
    {
        $transaction->update([
            'status' => IntercompanyTransaction::STATUS_APPROVED,
            'approved_by' => User::query()->where('email', config('app.admin'))->value('id'),
            'approved_at' => now(),
        ]);

        return $transaction;
    }

    private function seedEliminationRules(): void
    {
        $rules = [
            ['Eliminasi piutang dan utang antar perusahaan', 'receivable_payable', '11900', '21900'],
            ['Eliminasi pendapatan dan beban antar perusahaan', 'revenue_expense', '41950', '51950'],
        ];

        foreach ($rules as [$name, $type, $source, $target]) {
            IntercompanyEliminationRule::query()->updateOrCreate(
                ['rule_type' => $type, 'source_account_code' => $source, 'target_account_code' => $target],
                ['name' => $name, 'is_active' => true],
            );
        }
    }

    private function seedConsolidationRun(FiscalYear $fiscalYear, Currency $reporting, string $asOfDate, string $notes, string $finalStatus = ConsolidationRun::STATUS_COMPLETED): ConsolidationRun
    {
        $parent = $this->companies['NDS'];

        $existing = ConsolidationRun::query()
            ->where('parent_company_id', $parent->id)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->whereDate('as_of_date', $asOfDate)
            ->where('reporting_currency_id', $reporting->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $run = $this->runConsolidation->execute([
            'parent_company_id' => $parent->id,
            'fiscal_year_id' => $fiscalYear->id,
            'as_of_date' => $asOfDate,
            'reporting_currency_id' => $reporting->id,
            'notes' => $notes,
        ]);

        return $this->applyFinalStatus($run, $finalStatus);
    }

    /**
     * Run baru selalu `completed` (setelah dihitung); `draft` dan `locked` dipasang sesudahnya, sama seperti
     * penguncian lewat controller (pengunci + waktu kunci).
     */
    private function applyFinalStatus(ConsolidationRun $run, string $status): ConsolidationRun
    {
        if ($status === ConsolidationRun::STATUS_COMPLETED) {
            return $run;
        }

        $run->update([
            'status' => $status,
            'locked_by' => $status === ConsolidationRun::STATUS_LOCKED ? User::query()->where('email', config('app.admin'))->value('id') : null,
            'locked_at' => $status === ConsolidationRun::STATUS_LOCKED ? Carbon::parse($run->as_of_date)->addDays(10)->setTime(9, 0) : null,
        ]);

        return $run->refresh();
    }

    /**
     * Eliminasi laba persediaan belum terealisasi atas penjualan antar entitas (manual, satu kali).
     */
    private function seedManualElimination(ConsolidationRun $run): void
    {
        $description = 'Eliminasi laba belum terealisasi atas persediaan antar entitas';

        if ($run->isLocked() || ConsolidationElimination::query()->where('consolidation_run_id', $run->id)->where('description', $description)->exists()) {
            return;
        }

        ConsolidationElimination::query()->create([
            'consolidation_run_id' => $run->id,
            'elimination_type' => ConsolidationElimination::TYPE_MANUAL_UNREALIZED_PROFIT,
            'source_company_id' => $this->companies['NDS']->id,
            'target_company_id' => $this->companies['NLM']->id,
            'debit_account_code' => '41000',
            'credit_account_code' => '11300',
            'amount' => '5000000.00',
            'description' => $description,
            'is_automatic' => false,
        ]);

        $this->recompute->execute($run);
    }

    /**
     * @return array<string, Account>
     */
    private function accountMap(): array
    {
        $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

        return Account::query()
            ->where('coa_version_id', $coa->id)
            ->whereIn('code', self::REQUIRED_ACCOUNTS)
            ->get()
            ->keyBy('code')
            ->all();
    }
}

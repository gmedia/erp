<?php

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\IntercompanyInventoryLotLedger;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo buku akuntansi paralel dan eliminasi persediaan antar perusahaan (T9A-PR10, #1697).
 *
 * Idempoten: buku, jurnal delta, dan lot antar perusahaan dikunci pada kunci alaminya
 * sehingga seed ulang tidak menggandakan data. Tidak melakukan apa pun di production.
 */
return new class extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $company = Company::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if (! $company instanceof Company) {
            return;
        }

        $companyId = (int) $company->id;
        AccountingBook::ensureStatutory($companyId);

        $books = [
            [
                'code' => AccountingBook::CODE_IFRS,
                'name' => 'IFRS Group Reporting Book',
                'standard' => 'IFRS',
                'description' => 'Buku pelaporan grup dengan penyesuaian standar akuntansi internasional.',
            ],
            [
                'code' => AccountingBook::CODE_TAX,
                'name' => 'Fiscal Tax Reconciliation Book',
                'standard' => 'TAX',
                'description' => 'Buku rekonsiliasi fiskal untuk kebutuhan pelaporan pajak perusahaan.',
            ],
        ];

        foreach ($books as $book) {
            AccountingBook::query()->updateOrCreate(
                [
                    'company_id' => $companyId,
                    'code' => $book['code'],
                ],
                [
                    'name' => $book['name'],
                    'standard' => $book['standard'],
                    'ledger_mode' => AccountingBook::MODE_EXTENSION,
                    'base_book_code' => AccountingBook::CODE_STATUTORY,
                    'is_active' => true,
                    'description' => $book['description'],
                ],
            );
        }

        $fiscalYear = $this->resolveOpenFiscalYear();

        if ($fiscalYear instanceof FiscalYear) {
            $this->seedDeltaJournals($companyId, $fiscalYear);
        }

        $this->seedIntercompanyLots($companyId, $fiscalYear);
    }

    private function resolveOpenFiscalYear(): ?FiscalYear
    {
        $current = DemoCalendar::currentFiscalYear();

        if ($current instanceof FiscalYear && $current->isOpen()) {
            return $current;
        }

        return FiscalYear::query()
            ->where('status', 'open')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();
    }

    private function seedDeltaJournals(int $companyId, FiscalYear $fiscalYear): void
    {
        $coaVersionId = CoaVersion::query()
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('status', 'active')
            ->value('id');

        if ($coaVersionId === null) {
            return;
        }

        $accounts = Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->whereIn('code', ['52000', '12510', '52210', '21250', '22500', '51430'])
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->get()
            ->keyBy('code');

        $ifrsDebit = $accounts->get('52000');
        $ifrsCredit = $accounts->get('12510') ?? $accounts->get('22500') ?? $accounts->get('21250');
        $taxDebit = $accounts->get('52210') ?? $accounts->get('51430') ?? $accounts->get('52000');
        $taxCredit = $accounts->get('21250') ?? $accounts->get('22500');

        $year = $fiscalYear->start_date->format('Y');

        if ($ifrsDebit instanceof Account && $ifrsCredit instanceof Account && $ifrsDebit->id !== $ifrsCredit->id) {
            $this->seedDeltaJournal(
                $companyId,
                $fiscalYear,
                AccountingBook::CODE_IFRS,
                'IFRS-ADJ-' . $year . '-001',
                'Penyesuaian beban penyusutan aset hak-guna IFRS 16',
                $ifrsDebit,
                $ifrsCredit,
                '1250000.00',
                'Beban penyusutan aset hak-guna',
                'Akumulasi penyusutan aset hak-guna',
            );
        }

        if ($taxDebit instanceof Account && $taxCredit instanceof Account && $taxDebit->id !== $taxCredit->id) {
            $this->seedDeltaJournal(
                $companyId,
                $fiscalYear,
                AccountingBook::CODE_TAX,
                'TAX-ADJ-' . $year . '-001',
                'Penyesuaian beban operasional untuk rekonsiliasi fiskal',
                $taxDebit,
                $taxCredit,
                '850000.00',
                'Beban operasional fiskal',
                'Akrual beban operasional',
            );
        }
    }

    private function seedDeltaJournal(
        int $companyId,
        FiscalYear $fiscalYear,
        string $bookCode,
        string $reference,
        string $description,
        Account $debitAccount,
        Account $creditAccount,
        string $amount,
        string $debitMemo,
        string $creditMemo,
    ): void {
        $exists = JournalEntry::query()
            ->where('company_id', $companyId)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('book_code', $bookCode)
            ->where('reference', $reference)
            ->exists();

        if ($exists) {
            return;
        }

        $entryDate = $this->resolvePostingDate($fiscalYear, $companyId, $bookCode);

        if ($entryDate === null) {
            return;
        }

        $entry = JournalEntry::query()->create([
            'company_id' => $companyId,
            'book_code' => $bookCode,
            'fiscal_year_id' => $fiscalYear->id,
            'entry_number' => $this->nextJournalNumber($fiscalYear),
            'entry_date' => $entryDate,
            'reference' => $reference,
            'description' => $description,
            'status' => 'posted',
            'journal_type' => 'adjusting',
            'branch_id' => null,
            'created_by' => null,
            'posted_by' => null,
            'posted_at' => Carbon::parse($entryDate)->startOfDay(),
        ]);

        $entry->lines()->createMany([
            [
                'account_id' => $debitAccount->id,
                'branch_id' => null,
                'debit' => $amount,
                'credit' => '0.00',
                'memo' => $debitMemo,
            ],
            [
                'account_id' => $creditAccount->id,
                'branch_id' => null,
                'debit' => '0.00',
                'credit' => $amount,
                'memo' => $creditMemo,
            ],
        ]);
    }

    private function resolvePostingDate(FiscalYear $fiscalYear, int $companyId, string $bookCode): ?string
    {
        $guard = app(AssertPeriodOpenForPostingAction::class);
        $start = $fiscalYear->start_date->copy()->startOfDay();
        $end = $fiscalYear->end_date->copy()->endOfDay();
        $today = Carbon::today();

        $candidates = [];

        if ($today->greaterThanOrEqualTo($start) && $today->lessThanOrEqualTo($end)) {
            $candidates[] = $today->copy();
        }

        $cursor = $start->copy()->startOfMonth();

        while ($cursor->lessThanOrEqualTo($end)) {
            $candidates[] = $cursor->copy()->addDays(14);
            $cursor->addMonth();
        }

        foreach ($candidates as $candidate) {
            if ($candidate->greaterThan($end)) {
                continue;
            }

            if (! $guard->isLocked((int) $fiscalYear->id, $candidate, $companyId, null, $bookCode)) {
                return $candidate->format('Y-m-d');
            }
        }

        return null;
    }

    private function nextJournalNumber(FiscalYear $fiscalYear): string
    {
        $prefix = 'JV-' . $fiscalYear->start_date->format('Y') . '-';

        $last = JournalEntry::query()
            ->where('entry_number', 'like', $prefix . '%')
            ->orderByDesc('entry_number')
            ->value('entry_number');

        $sequence = $last === null ? 1 : ((int) substr((string) $last, -5)) + 1;

        return $prefix . str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }

    private function seedIntercompanyLots(int $parentCompanyId, ?FiscalYear $fiscalYear): void
    {
        if (Company::query()->count() < 2) {
            return;
        }

        $subsidiary = Company::query()
            ->whereKeyNot($parentCompanyId)
            ->orderByRaw('CASE WHEN parent_company_id = ? THEN 0 ELSE 1 END', [$parentCompanyId])
            ->orderBy('id')
            ->first();

        $product = Product::query()->orderBy('id')->first();

        if (! $subsidiary instanceof Company || ! $product instanceof Product) {
            return;
        }

        $year = $fiscalYear instanceof FiscalYear
            ? $fiscalYear->start_date->format('Y')
            : Carbon::today()->format('Y');

        $transferDate = $fiscalYear instanceof FiscalYear
            ? $fiscalYear->start_date->copy()->startOfMonth()->addMonths(2)->addDays(14)
            : Carbon::today();

        if ($fiscalYear instanceof FiscalYear && $transferDate->greaterThan($fiscalYear->end_date)) {
            $transferDate = $fiscalYear->end_date->copy();
        }

        $lots = [
            [
                'seller_company_id' => $parentCompanyId,
                'buyer_company_id' => (int) $subsidiary->id,
                'lot_code' => 'LOT-IC-' . $year . '-001',
                'transfer_reference' => 'TR-IC-' . $year . '-001',
                'quantity_transferred' => '120.0000',
                'quantity_on_hand' => '45.0000',
                'seller_unit_cost_functional' => '850000.0000',
                'buyer_unit_cost_functional' => '1050000.0000',
                'notes' => 'Transfer persediaan perangkat jaringan dari induk ke anak perusahaan.',
            ],
            [
                'seller_company_id' => (int) $subsidiary->id,
                'buyer_company_id' => $parentCompanyId,
                'lot_code' => 'LOT-IC-' . $year . '-002',
                'transfer_reference' => 'TR-IC-' . $year . '-002',
                'quantity_transferred' => '80.0000',
                'quantity_on_hand' => '30.0000',
                'seller_unit_cost_functional' => '420000.0000',
                'buyer_unit_cost_functional' => '510000.0000',
                'notes' => 'Transfer persediaan suku cadang dari anak ke induk perusahaan.',
            ],
        ];

        foreach ($lots as $lot) {
            IntercompanyInventoryLotLedger::query()->updateOrCreate(
                [
                    'buyer_company_id' => $lot['buyer_company_id'],
                    'product_id' => $product->id,
                    'lot_code' => $lot['lot_code'],
                ],
                [
                    'parent_company_id' => $parentCompanyId,
                    'seller_company_id' => $lot['seller_company_id'],
                    'transfer_reference' => $lot['transfer_reference'],
                    'transfer_date' => $transferDate->format('Y-m-d'),
                    'quantity_transferred' => $lot['quantity_transferred'],
                    'quantity_on_hand' => $lot['quantity_on_hand'],
                    'seller_unit_cost_functional' => $lot['seller_unit_cost_functional'],
                    'buyer_unit_cost_functional' => $lot['buyer_unit_cost_functional'],
                    'notes' => $lot['notes'],
                ],
            );
        }
    }
};

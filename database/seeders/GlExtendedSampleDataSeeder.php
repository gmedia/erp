<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\BankReconciliation;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\RecurringJournal;
use App\Models\User;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GlExtendedSampleDataSeeder extends Seeder
{
    /** Awalan referensi jurnal manual draf demo; dikecualikan dari kunci renumber jurnal pengguna di DatabaseSeeder. */
    public const DRAFT_REFERENCE_PREFIX = 'MNL-DRAFT-';

    public function run(): void
    {
        $user = User::query()->first() ?? User::factory()->create();
        $fiscalYear = DemoCalendar::currentFiscalYear() ?? FiscalYear::factory()->create([
            'name' => 'FY 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);
        $accounts = $this->accounts();

        DB::transaction(function () use ($fiscalYear, $accounts, $user): void {
            $this->seedRecurringJournals($fiscalYear, $accounts, $user);
            $this->seedBankReconciliations($fiscalYear, $accounts, $user);
            $this->seedPeriodClosings($fiscalYear, $accounts, $user);
            $this->seedAccountBalances($fiscalYear, $accounts);
            $this->seedDraftManualJournal($fiscalYear, $accounts, $user);
        });
    }

    /**
     * @return Collection<int, Account>
     */
    private function accounts(): Collection
    {
        // Hanya akun daun: akun induk (punya anak) tidak boleh dipakai jurnal (#437).
        $accounts = Account::query()
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->orderBy('code')
            ->take(5)
            ->get();

        if ($accounts->count() >= 5) {
            return $accounts;
        }

        return $accounts->merge(Account::factory()->count(5 - $accounts->count())->create());
    }

    private function seedRecurringJournals(FiscalYear $fiscalYear, Collection $accounts, User $user): void
    {
        // Beban operasional tetap memakai akun G&A (52000) dan bank (11110) dari COA aktif,
        // bukan akun daun pertama (yang bisa berupa aset) seperti versi lama (#603 review host).
        $coaVersionId = DemoCalendar::currentCoaVersionId();

        $expenseAccount = $coaVersionId === null
            ? null
            : Account::query()
                ->where('coa_version_id', $coaVersionId)
                ->where('code', '52000')
                ->where('is_active', true)
                ->first();

        $bankAccount = $coaVersionId === null
            ? null
            : Account::query()
                ->where('coa_version_id', $coaVersionId)
                ->where('code', '11110')
                ->where('is_active', true)
                ->first();

        $expenseAccount ??= $accounts->first();
        $bankAccount ??= $accounts->get(1) ?? $accounts->first();

        $definitions = [
            ['name' => 'Sewa Kantor Bulanan', 'amount' => 5000000, 'frequency' => 'monthly'],
            ['name' => 'Gaji Karyawan Bulanan', 'amount' => 10000000, 'frequency' => 'monthly'],
            ['name' => 'Listrik dan Air', 'amount' => 2000000, 'frequency' => 'monthly'],
            ['name' => 'Internet dan Telepon', 'amount' => 1000000, 'frequency' => 'monthly'],
            ['name' => 'Jasa Kebersihan', 'amount' => 2000000, 'frequency' => 'monthly'],
        ];

        foreach ($definitions as $index => $definition) {
            $name = $definition['name'];

            // Bersihkan nama demo lama (W5-22/W6-13).
            $legacyNames = [
                'Recurring Journal Sample ' . ($index + 1),
                'Jurnal Berulang Beban Operasional ' . ($index + 1),
            ];

            foreach ($legacyNames as $legacyName) {
                $legacyJournals = RecurringJournal::where('name', $legacyName)
                    ->where('fiscal_year_id', $fiscalYear->id)
                    ->get();

                foreach ($legacyJournals as $legacyJournal) {
                    if (RecurringJournal::where('name', $name)->where('fiscal_year_id', $fiscalYear->id)->exists()) {
                        $legacyJournal->lines()->delete();
                        $legacyJournal->delete();
                    } else {
                        $legacyJournal->update(['name' => $name]);

                        break;
                    }
                }
            }

            $journal = RecurringJournal::updateOrCreate(
                ['name' => $name, 'fiscal_year_id' => $fiscalYear->id],
                [
                    'description' => $name . ' - {MM}/{YYYY}',
                    'reference_template' => 'RJ-{YYYY}-{MM}-{DD}-' . str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                    'frequency' => $definition['frequency'],
                    // Selalu jadwal berikutnya, tidak pernah di masa lalu (W6-13).
                    // Semua jurnal bulanan berbagi satu bulan jadwal (W7-15).
                    'next_run_date' => now()->startOfMonth()->addMonth(),
                    'total_amount' => $definition['amount'],
                    // Template demo diposting otomatis agar riwayat run bulanan mengisi GL
                    // lewat ExecuteRecurringJournalAction (#603 butir 1).
                    'auto_post' => true,
                    'created_by' => $user->id,
                ],
            );

            $journal->lines()->delete();
            $journal->lines()->createMany([
                [
                    'account_id' => $expenseAccount->id,
                    'debit' => $definition['amount'],
                    'credit' => 0,
                    'memo' => 'Beban operasional bulanan',
                ],
                [
                    'account_id' => $bankAccount->id,
                    'debit' => 0,
                    'credit' => $definition['amount'],
                    'memo' => 'Kas keluar untuk beban operasional',
                ],
            ]);
        }
    }

    private function seedBankReconciliations(FiscalYear $fiscalYear, Collection $accounts, User $user): void
    {
        // Akun rekonsiliasi harus akun bank leaf, bukan akun induk (W5-21).
        $bankAccount = Account::query()
            ->where('code', '11110')
            ->first() ?? $accounts[0];

        // Bulan lalu sudah berakhir: Completed dengan selisih 0 (W7-15).
        // Bulan berjalan belum berakhir dan belum selesai: In Progress dengan selisih nyata.
        $periods = [
            [
                'status' => 'in_progress',
                'period' => now()->startOfMonth(),
                'balance' => 10500000,
                'difference' => 25000,
                'completedAt' => null,
            ],
            [
                'status' => 'completed',
                'period' => now()->startOfMonth()->subMonth(),
                'balance' => 10000000,
                'difference' => 0,
                'completedAt' => now()->startOfMonth()->subMonth()->endOfMonth()->addDays(2),
            ],
        ];

        foreach ($periods as $period) {
            $periodStart = $period['period'];
            $periodEnd = $periodStart->copy()->endOfMonth();

            $reconciliation = BankReconciliation::updateOrCreate(
                [
                    'account_id' => $bankAccount->id,
                    'period_start' => $periodStart->toDateString(),
                    'period_end' => $periodEnd->toDateString(),
                ],
                [
                    'fiscal_year_id' => $fiscalYear->id,
                    'reconciliation_date' => $periodEnd->toDateString(),
                    'statement_balance' => $period['balance'],
                    'book_balance' => $period['balance'] - $period['difference'],
                    'reconciled_balance' => $period['balance'] - $period['difference'],
                    'difference' => $period['difference'],
                    'status' => $period['status'],
                    'completed_by' => $period['completedAt'] ? $user->id : null,
                    'completed_at' => $period['completedAt'],
                    'created_by' => $user->id,
                ],
            );

            $reconciliation->items()->delete();
            $reconciliation->items()->createMany([
                [
                    'transaction_date' => $periodStart->toDateString(),
                    'description' => 'Biaya administrasi bank',
                    'debit' => 0,
                    'credit' => 25000,
                    'type' => 'bank_fee',
                    'is_reconciled' => true,
                ],
                [
                    'transaction_date' => $periodEnd->toDateString(),
                    'description' => 'Pendapatan bunga bank',
                    'debit' => 25000,
                    'credit' => 0,
                    'type' => 'interest',
                    'is_reconciled' => $period['status'] === 'completed',
                ],
            ]);
        }
    }

    private function seedPeriodClosings(FiscalYear $fiscalYear, Collection $accounts, User $user): void
    {
        $periodYear = (int) $fiscalYear->start_date->format('Y');

        foreach ([1, 2] as $month) {
            PeriodClosing::updateOrCreate(
                [
                    'fiscal_year_id' => $fiscalYear->id,
                    'period_month' => $month,
                    'period_year' => $periodYear,
                    'closing_type' => 'monthly',
                ],
                [
                    // Draft: penutupan dilakukan DemoPeriodClosingSeeder lewat ClosePeriodAction
                    // setelah semua transaksi tercatat (#571).
                    'status' => 'draft',
                    'retained_earnings_account_id' => $accounts[2]->id,
                    'created_by' => $user->id,
                ],
            );
        }

        PeriodClosing::updateOrCreate(
            [
                'fiscal_year_id' => $fiscalYear->id,
                'period_month' => 3,
                'period_year' => $periodYear,
                'closing_type' => 'monthly',
            ],
            [
                'status' => 'draft',
                'retained_earnings_account_id' => $accounts[2]->id,
                'created_by' => $user->id,
            ],
        );
    }

    /**
     * Satu jurnal manual `draft` (seimbang) di tahun fiskal berjalan agar halaman Jurnal Umum dan Posting Jurnal punya
     * contoh dokumen yang belum diposting (#1163). Berstatus draf, sehingga tidak masuk saldo terposting, neraca saldo,
     * maupun ringkasan keuangan. Tanggal = awal bulan berjalan (di dalam tahun fiskal terbuka). Idempoten lewat
     * (referensi, tahun fiskal); isi barisnya dibuat ulang hanya bila jurnal baru dibuat.
     *
     * @param  Collection<int, Account>  $accounts
     */
    private function seedDraftManualJournal(FiscalYear $fiscalYear, Collection $accounts, User $user): void
    {
        $reference = self::DRAFT_REFERENCE_PREFIX . $fiscalYear->name . '-001';

        if (JournalEntry::query()->where('fiscal_year_id', $fiscalYear->id)->where('reference', $reference)->exists()) {
            return;
        }

        $coaVersionId = DemoCalendar::currentCoaVersionId();
        $codes = ['52000', '11110'];
        $resolved = $coaVersionId === null
            ? collect()
            : Account::query()->where('coa_version_id', $coaVersionId)->whereIn('code', $codes)->where('is_active', true)->get()->keyBy('code');

        $expense = $resolved->get('52000') ?? $accounts->first();
        $bank = $resolved->get('11110') ?? $accounts->get(1) ?? $accounts->first();
        $amount = '3250000.00';
        $entryDate = now()->startOfMonth()->toDateString();

        $entry = JournalEntry::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'entry_number' => 'JV-' . $fiscalYear->name . '-' . $this->nextDraftSequence($fiscalYear),
            'entry_date' => $entryDate,
            'reference' => $reference,
            'description' => 'Penyesuaian beban perjalanan dinas menunggu verifikasi',
            'status' => 'draft',
            'journal_type' => 'general',
            'created_by' => $user->id,
        ]);

        $entry->lines()->createMany([
            ['account_id' => $expense->id, 'debit' => $amount, 'credit' => '0.00', 'memo' => 'Beban perjalanan dinas'],
            ['account_id' => $bank->id, 'debit' => '0.00', 'credit' => $amount, 'memo' => 'Pengeluaran kas untuk perjalanan dinas'],
        ]);
    }

    /**
     * Nomor urut JV berikutnya pada tahun fiskal (lima digit), sama dengan aturan CreateJournalEntryAction.
     */
    private function nextDraftSequence(FiscalYear $fiscalYear): string
    {
        $last = JournalEntry::query()
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('entry_number', 'like', 'JV-' . $fiscalYear->name . '-%')
            ->orderByDesc('entry_number')
            ->value('entry_number');

        $sequence = $last === null ? 1 : ((int) substr((string) $last, -5)) + 1;

        return str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }

    private function seedAccountBalances(FiscalYear $fiscalYear, Collection $accounts): void
    {
        $periodYear = (int) $fiscalYear->start_date->format('Y');

        foreach ($accounts->take(4) as $account) {
            foreach ([1, 2, 3] as $month) {
                AccountBalance::updateOrCreate(
                    [
                        'account_id' => $account->id,
                        'fiscal_year_id' => $fiscalYear->id,
                        'period_month' => $month,
                        'period_year' => $periodYear,
                    ],
                    [
                        'opening_balance' => 1000000 * $month,
                        'debit_total' => 250000 * $month,
                        'credit_total' => 125000 * $month,
                        'movement' => 125000 * $month,
                        'closing_balance' => (1000000 * $month) + (125000 * $month),
                        'last_recalculated_at' => now(),
                    ],
                );
            }
        }
    }
}

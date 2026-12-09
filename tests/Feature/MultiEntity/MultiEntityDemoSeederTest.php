<?php

use App\Models\Account;
use App\Models\Company;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\ExchangeRate;
use App\Models\IntercompanyEliminationRule;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntry;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MultiEntityDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class)->group('multi-entity');

/**
 * Snapshot jumlah baris seluruh tabel yang disentuh seeder, untuk membuktikan seed ulang tidak menambah apa pun.
 *
 * @return array<string, int>
 */
function meSeederCounts(): array
{
    return [
        'companies' => Company::query()->count(),
        'branches' => DB::table('branches')->count(),
        'exchange_rates' => ExchangeRate::query()->count(),
        'journal_entries' => JournalEntry::query()->count(),
        'journal_entry_lines' => DB::table('journal_entry_lines')->count(),
        'intercompany_transactions' => IntercompanyTransaction::query()->count(),
        'elimination_rules' => IntercompanyEliminationRule::query()->count(),
        'consolidation_runs' => ConsolidationRun::query()->count(),
        'consolidation_eliminations' => ConsolidationElimination::query()->count(),
        'document_sequences' => DB::table('document_sequences')->count(),
    ];
}

function meSeedBaseline(): void
{
    test()->seed(CurrencySeeder::class);
    test()->seed(CoaSeeder::class);
}

describe('MultiEntityDemoSeeder opt-in', function () {
    it('DatabaseSeeder bawaan tetap satu perusahaan dan tidak memanggil MultiEntityDemoSeeder', function () {
        $this->seed(DatabaseSeeder::class);

        expect(Company::query()->count())->toBe(1)
            ->and(IntercompanyTransaction::query()->count())->toBe(0)
            ->and(ConsolidationRun::query()->count())->toBe(0);

        $source = File::get(base_path('database/seeders/DatabaseSeeder.php'));
        expect($source)->not->toContain('MultiEntityDemoSeeder');
    });

    it('membuat grup tiga entitas dengan kepemilikan, mata uang fungsional, dan cabang yang realistis', function () {
        meSeedBaseline();
        $this->seed(DatabaseSeeder::class);
        $before = Company::query()->count();

        $this->seed(MultiEntityDemoSeeder::class);

        expect(Company::query()->count())->toBe($before + 3);

        $parent = Company::query()->where('code', 'NDS')->firstOrFail();
        $logistics = Company::query()->where('code', 'NLM')->firstOrFail();
        $trading = Company::query()->where('code', 'NTP')->firstOrFail();

        expect($parent->name)->toBe('PT Nusantara Distribusi Sejahtera')
            ->and($parent->parent_company_id)->toBeNull()
            ->and($parent->baseCurrency->code)->toBe('IDR')
            ->and($logistics->name)->toBe('PT Nusantara Logistik Mandiri')
            ->and($logistics->parent_company_id)->toBe($parent->id)
            ->and($logistics->ownership_percentage)->toBe('80.00')
            ->and($logistics->baseCurrency->code)->toBe('IDR')
            ->and($trading->name)->toBe('Nusantara Trading Pte. Ltd.')
            ->and($trading->ownership_percentage)->toBe('100.00')
            ->and($trading->baseCurrency->code)->toBe('SGD')
            ->and($trading->acquisition_exchange_rate)->toBe('11500.000000')
            ->and(Company::query()->where('is_default', true)->count())->toBe(1);

        foreach ([$parent, $logistics, $trading] as $company) {
            expect($company->branches()->count())->toBeGreaterThanOrEqual(1);
        }
    });

    it('idempoten: dua kali berturut-turut tidak menambah baris apa pun', function () {
        meSeedBaseline();

        $this->seed(MultiEntityDemoSeeder::class);
        $first = meSeederCounts();
        $firstNumbers = IntercompanyTransaction::query()->orderBy('id')->pluck('transaction_number')->all();
        $firstRun = ConsolidationRun::query()->whereDate('as_of_date', '2026-06-30')->firstOrFail()->only(['run_number', 'ulid', 'summary_json']);

        $this->seed(MultiEntityDemoSeeder::class);
        $second = meSeederCounts();

        expect($second)->toBe($first)
            ->and($first['intercompany_transactions'])->toBe(9)
            ->and($first['consolidation_runs'])->toBe(3)
            ->and(IntercompanyTransaction::query()->orderBy('id')->pluck('transaction_number')->all())->toBe($firstNumbers)
            ->and(ConsolidationRun::query()->whereDate('as_of_date', '2026-06-30')->firstOrFail()->only(['run_number', 'ulid', 'summary_json']))->toBe($firstRun);
    });

    it('transaksi antar perusahaan berpasangan: jurnal cermin posted seimbang per entitas', function () {
        meSeedBaseline();
        $this->seed(MultiEntityDemoSeeder::class);

        $transactions = IntercompanyTransaction::query()->orderBy('id')->get();

        expect($transactions->pluck('transaction_number')->all())->toBe([
            'IC-2026-000001', 'IC-2026-000002', 'IC-2026-000003', 'IC-2026-000004', 'IC-2026-000005', 'IC-2026-000006',
            'IC-2026-000007', 'IC-2026-000008', 'IC-2026-000009',
        ])
            ->and($transactions->countBy('status')->all())->toBe([
                'posted' => 4, 'draft' => 1, 'pending_approval' => 1, 'approved' => 1, 'reversed' => 1, 'cancelled' => 1,
            ]);

        foreach ($transactions->where('status', 'posted') as $transaction) {
            expect($transaction->source_journal_entry_id)->not->toBeNull()
                ->and($transaction->target_journal_entry_id)->not->toBeNull()
                ->and($transaction->source_company_id)->not->toBe($transaction->target_company_id);

            foreach ([$transaction->source_journal_entry_id, $transaction->target_journal_entry_id] as $journalId) {
                $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $journalId)->get();
                $debit = $lines->reduce(fn (string $carry, object $line): string => bcadd($carry, (string) $line->debit, 2), '0.00');
                $credit = $lines->reduce(fn (string $carry, object $line): string => bcadd($carry, (string) $line->credit, 2), '0.00');

                expect(bcsub($debit, $credit, 2))->toBe('0.00');
            }
        }

        // Jurnal hanya ada pada transaksi yang pernah diposting (posted dan reversed); sisanya belum/tidak berjurnal.
        foreach ($transactions->whereNotIn('status', ['posted', 'reversed']) as $transaction) {
            expect($transaction->source_journal_entry_id)->toBeNull();
        }
    });

    it('aturan eliminasi aktif dan satu eliminasi manual pada run', function () {
        meSeedBaseline();
        $this->seed(MultiEntityDemoSeeder::class);

        expect(IntercompanyEliminationRule::query()->where('is_active', true)->pluck('rule_type')->sort()->values()->all())
            ->toBe(['receivable_payable', 'revenue_expense']);

        $run = ConsolidationRun::query()->whereDate('as_of_date', '2026-06-30')->firstOrFail();
        $manual = $run->eliminations()->where('is_automatic', false)->get();
        $automatic = $run->eliminations()->where('is_automatic', true)->get();

        expect($manual)->toHaveCount(1)
            ->and($manual->first()->elimination_type)->toBe(ConsolidationElimination::TYPE_MANUAL_UNREALIZED_PROFIT)
            ->and($automatic->count())->toBeGreaterThanOrEqual(1);
    });

    it('run konsolidasi membekukan snapshot kurs dan persamaan neraca seimbang dengan NCI 34000', function () {
        meSeedBaseline();
        $this->seed(MultiEntityDemoSeeder::class);

        $run = ConsolidationRun::query()->whereDate('as_of_date', '2026-06-30')->firstOrFail();
        $snapshots = collect($run->rate_snapshots)->keyBy('company_code');

        expect($run->run_number)->toStartWith('CNS-2026-')
            ->and($run->status)->toBe('completed')
            ->and($run->as_of_date->toDateString())->toBe('2026-06-30')
            ->and($snapshots->keys()->sort()->values()->all())->toBe(['NDS', 'NLM', 'NTP'])
            ->and($snapshots['NDS']['closing_rate'])->toBe('1.000000')
            ->and($snapshots['NLM']['ownership_percentage'])->toBe('80.0000')
            ->and($snapshots['NTP']['functional_currency_code'])->toBe('SGD')
            ->and($snapshots['NTP']['closing_rate'])->toBe('12050.000000')
            ->and($snapshots['NTP']['historical_rate'])->toBe('11500.000000');

        $summary = $run->summary_json;
        $report = $run->report_snapshot_json;

        // Aset == Liabilitas + Ekuitas pengendali + NCI (34000), tepat 0,00.
        $right = bcadd(bcadd($summary['total_liabilities'], $summary['controlling_equity'], 2), $summary['nci_equity'], 2);

        expect(bcsub($summary['total_assets'], $right, 2))->toBe('0.00')
            ->and($summary['balance_diff'])->toBe('0.00')
            ->and($report['balance_sheet']['balance_diff'])->toBe('0.00')
            ->and(bccomp($summary['nci_equity'], '0', 2))->toBe(1)
            ->and(bccomp($summary['controlling_cta'], '0', 2))->not->toBe(0)
            ->and(bccomp($summary['total_eliminations'], '0', 2))->toBe(1);
    });

    it('data demo tidak memuat penanda sample, dummy, test, contoh, atau lorem dan tanpa brand hardcode', function () {
        meSeedBaseline();
        $this->seed(MultiEntityDemoSeeder::class);

        $visible = collect()
            ->merge(Company::query()->pluck('name'))
            ->merge(Company::query()->pluck('legal_name'))
            ->merge(DB::table('branches')->pluck('name'))
            ->merge(IntercompanyTransaction::query()->pluck('description'))
            ->merge(IntercompanyTransaction::query()->pluck('reference'))
            ->merge(JournalEntry::query()->pluck('description'))
            ->merge(JournalEntry::query()->pluck('reference'))
            ->merge(IntercompanyEliminationRule::query()->pluck('name'))
            ->merge(ConsolidationElimination::query()->pluck('description'))
            ->merge(ConsolidationRun::query()->pluck('notes'))
            ->filter()
            ->implode(' | ');

        expect($visible)->not->toMatch('/sample|dummy|\btest\b|contoh|lorem|gmedia/i');

        $source = File::get(base_path('database/seeders/MultiEntityDemoSeeder.php'));
        expect($source)->not->toMatch('/gmedia/i');
    });

    it('berjalan mandiri pada database kosong: menyiapkan mata uang dan COA 2026 sendiri', function () {
        $this->seed(MultiEntityDemoSeeder::class);

        expect(Company::query()->whereIn('code', ['NDS', 'NLM', 'NTP'])->count())->toBe(3)
            ->and(Account::query()->whereIn('code', ['11900', '21900', '33000', '34000', '41950', '51950'])->count())->toBeGreaterThanOrEqual(6)
            ->and(ConsolidationRun::query()->count())->toBe(3);
    });
});

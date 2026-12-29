<?php

use App\Actions\Reports\GetGeneralLedgerReportAction;
use App\Actions\Reports\GetTrialBalanceReportAction;
use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('financial-reports');

/**
 * Tahun fiskal dengan COA sendiri; kode akun sama di setiap tahun.
 *
 * @return array{year: FiscalYear, accounts: array<string, Account>}
 */
function fobYear(int $year): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $accounts = [];

    foreach ([
        '11110' => ['Kas Bank', 'asset', 'debit', true],
        '21100' => ['Utang Usaha', 'liability', 'credit', false],
        '31000' => ['Modal Disetor', 'equity', 'credit', false],
        '32000' => ['Laba Ditahan', 'equity', 'credit', false],
        '41000' => ['Penjualan', 'revenue', 'credit', false],
    ] as $code => [$name, $type, $normal, $isCash]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => (string) $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normal,
            'is_active' => true,
            'is_cash_flow' => $isCash,
            'parent_id' => null,
        ]);
    }

    return ['year' => $fiscalYear, 'accounts' => $accounts];
}

/**
 * @param  array{year: FiscalYear, accounts: array<string, Account>}  $world
 * @param  list<array{0: string, 1: int, 2: int}>  $lines
 */
function fobPost(array $world, string $date, array $lines, string $type = 'general', ?string $reference = null): void
{
    $entry = JournalEntry::factory()->create([
        'fiscal_year_id' => $world['year']->id,
        'entry_date' => $date,
        'status' => 'posted',
        'journal_type' => $type,
        'reference' => $reference,
    ]);

    foreach ($lines as [$code, $debit, $credit]) {
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $world['accounts'][$code]->id,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }
}

/** Transaksi 2025: modal 1.000 dan penjualan tunai 200; kas akhir tahun 1.200. */
function fobPrior(): array
{
    $prior = fobYear(2025);
    fobPost($prior, '2025-01-05', [['11110', 1000, 0], ['31000', 0, 1000]]);
    fobPost($prior, '2025-06-10', [['11110', 200, 0], ['41000', 0, 200]]);

    return $prior;
}

function fobClose(array $prior): void
{
    fobPost($prior, '2025-12-31', [['41000', 200, 0], ['32000', 0, 200]], 'closing');
}

function fobRollover(array $world, int $cash, int $capital, int $retained): void
{
    fobPost($world, $world['year']->start_date->toDateString(), [
        ['11110', $cash, 0], ['31000', 0, $capital], ['32000', 0, $retained],
    ], 'system', 'OPENING-FY-' . $world['year']->id);
}

/** Setiap laporan harus sepakat atas kas dan tetap seimbang. */
function fobAssertAgree(array $world, float $cash): void
{
    $id = $world['year']->id;
    $service = app(FinancialReportService::class);

    $sheet = $service->getBalanceSheet($id);
    expect(round((float) $sheet['totals']['assets'], 2))->toBe($cash, 'aset Neraca')
        ->and(round((float) $sheet['totals']['liabilities'] + (float) $sheet['totals']['equity'], 2))->toBe($cash, 'Neraca seimbang');

    $comparative = $service->getComparativeReport($id);
    expect(round((float) $comparative['totals']['assets'], 2))->toBe($cash, 'aset Perbandingan')
        ->and(round((float) $comparative['totals']['liabilities'] + (float) $comparative['totals']['equity'], 2))->toBe($cash);

    $trial = $service->getTrialBalance($id);
    $totals = $service->sumTrialBalanceTotals($trial);
    expect((float) collect($trial)->firstWhere('code', '11110')['debit'])->toBe($cash, 'kas Neraca Saldo')
        ->and($totals['total_debit'])->toBe($totals['total_credit'], 'Neraca Saldo seimbang');

    $detailed = app(GetTrialBalanceReportAction::class)->execute(['fiscal_year_id' => $id]);
    $row = collect($detailed['data'])->firstWhere('account_code', '11110');
    expect((float) $row['closing_balance'])->toBe($cash, 'kas Neraca Saldo Rinci')
        ->and($detailed['summary']['is_balanced'])->toBeTrue('Neraca Saldo Rinci seimbang');

    $ledger = app(GetGeneralLedgerReportAction::class)->execute([
        'fiscal_year_id' => $id,
        'account_id' => $world['accounts']['11110']->id,
    ]);
    expect((float) $ledger->last()['running_balance'])->toBe($cash, 'saldo berjalan Buku Besar');

    expect(round($service->getOpeningCashBalance($id) + $service->getCashNetChange($id), 2))->toBe($cash, 'kas akhir Arus Kas');
}

test('saldo tahun lalu dibawa otomatis tanpa jurnal pembuka', function () {
    $prior = fobPrior();
    fobClose($prior);
    $current = fobYear(2026);
    fobPost($current, '2026-02-01', [['11110', 50, 0], ['41000', 0, 50]]);

    fobAssertAgree($current, 1250.0);
});

test('laba tahun lalu yang belum ditutup tetap membuat laporan seimbang', function () {
    fobPrior();
    $current = fobYear(2026);
    fobPost($current, '2026-02-01', [['11110', 50, 0], ['41000', 0, 50]]);

    fobAssertAgree($current, 1250.0);

    $sheet = app(FinancialReportService::class)->getBalanceSheet($current['year']->id);
    expect((float) $sheet['totals']['current_year_earnings'])->toBe(50.0);
});

test('jurnal pembuka tidak dihitung dua kali', function () {
    $prior = fobPrior();
    fobClose($prior);
    $current = fobYear(2026);
    fobRollover($current, 1200, 1000, 200);
    fobPost($current, '2026-02-01', [['11110', 50, 0], ['41000', 0, 50]]);

    fobAssertAgree($current, 1250.0);

    $detailed = app(GetTrialBalanceReportAction::class)->execute(['fiscal_year_id' => $current['year']->id]);
    $cash = collect($detailed['data'])->firstWhere('account_code', '11110');
    expect((float) $cash['opening_balance'])->toBe(1200.0)
        ->and((float) $cash['debit_total'])->toBe(50.0);
});

test('tahun setelah jurnal pembuka hanya membawa saldo sejak jurnal pembuka itu', function () {
    $prior = fobPrior();
    fobClose($prior);
    $middle = fobYear(2026);
    fobRollover($middle, 1200, 1000, 200);
    fobPost($middle, '2026-02-01', [['11110', 50, 0], ['41000', 0, 50]]);
    $latest = fobYear(2027);
    fobPost($latest, '2027-03-01', [['11110', 25, 0], ['41000', 0, 25]]);

    fobAssertAgree($latest, 1275.0);
    fobAssertAgree($middle, 1250.0);
});

test('akun tahun lalu tanpa padanan di COA baru tidak hilang dari neraca', function () {
    $prior = fobPrior();
    fobClose($prior);
    $orphan = Account::factory()->create([
        'coa_version_id' => $prior['accounts']['11110']->coa_version_id,
        'code' => '11990',
        'name' => 'Uang Jaminan',
        'type' => 'asset',
        'normal_balance' => 'debit',
        'is_active' => true,
        'parent_id' => null,
    ]);
    $prior['accounts']['11990'] = $orphan;
    fobPost($prior, '2025-08-01', [['11990', 300, 0], ['11110', 0, 300]]);
    $current = fobYear(2026);

    $sheet = app(FinancialReportService::class)->getBalanceSheet($current['year']->id);

    expect(round((float) $sheet['totals']['assets'], 2))->toBe(1200.0)
        ->and(collect($sheet['assets'])->firstWhere('code', '11990')['balance'] ?? null)->toEqual(300.0);
});

test('laba rugi tahun berjalan tidak ikut membawa tahun lalu', function () {
    fobPrior();
    $current = fobYear(2026);
    fobPost($current, '2026-02-01', [['11110', 50, 0], ['41000', 0, 50]]);

    $statement = app(FinancialReportService::class)->getIncomeStatement($current['year']->id);

    expect((float) $statement['totals']['net_income'])->toBe(50.0);
});

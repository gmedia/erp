<?php

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\RecurringJournal;
use App\Models\RecurringJournalLine;
use App\Support\Demo\DemoCalendar;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RecurringJournalRunHistorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('recurring-journals');

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Template bulanan memakai akun COA tahun berjalan (beban 52000, bank 11110).
 */
function makeMonthlyRecurringTemplate(): RecurringJournal
{
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    $expense = Account::query()
        ->where('code', '52000')
        ->where('is_active', true)
        ->whereHas('coaVersion', fn ($query) => $query->where('fiscal_year_id', $fiscalYear->id))
        ->firstOrFail();

    $bank = Account::query()
        ->where('code', '11110')
        ->where('is_active', true)
        ->whereHas('coaVersion', fn ($query) => $query->where('fiscal_year_id', $fiscalYear->id))
        ->firstOrFail();

    $template = RecurringJournal::query()->create([
        'name' => 'Sewa Kantor Bulanan',
        'description' => 'Sewa kantor - {MM}/{YYYY}',
        'reference_template' => 'RJ-{YYYY}-{MM}-{DD}',
        'fiscal_year_id' => $fiscalYear->id,
        'frequency' => 'monthly',
        'next_run_date' => '2026-02-01',
        'last_run_date' => null,
        'total_amount' => 5000000,
        'auto_post' => true,
        'is_active' => true,
    ]);

    RecurringJournalLine::query()->create([
        'recurring_journal_id' => $template->id,
        'account_id' => $expense->id,
        'debit' => 5000000,
        'credit' => 0,
        'memo' => 'Beban sewa kantor',
    ]);

    RecurringJournalLine::query()->create([
        'recurring_journal_id' => $template->id,
        'account_id' => $bank->id,
        'debit' => 0,
        'credit' => 5000000,
        'memo' => 'Kas keluar untuk sewa kantor',
    ]);

    return $template;
}

/**
 * Kode akun bank (baris kredit) per tanggal jurnal, urut menurut tanggal.
 *
 * @return array<string, string> 'YYYY-MM-DD' => kode akun
 */
function recurringBankAccountCodesByDate(int $templateId): array
{
    return DB::table('journal_entries')
        ->join('journal_entry_lines', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
        ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
        ->where('journal_entries.source_type', RecurringJournal::class)
        ->where('journal_entries.source_id', $templateId)
        ->where('journal_entries.status', 'posted')
        ->where('journal_entry_lines.credit', '>', 0)
        ->orderBy('journal_entries.entry_date')
        ->get(['journal_entries.entry_date', 'accounts.code'])
        ->mapWithKeys(fn ($row): array => [substr((string) $row->entry_date, 0, 10) => (string) $row->code])
        ->all();
}

// #730 — jendela demo 13 bulan bisa dimulai di bulan mana pun. Bila jendela
// melewati batas tahun fiskal, akun template harus mengikuti COA tanggal jurnal,
// bukan "dua bulan pertama" yang diasumsikan selalu tahun lalu.
it('memilih COA dan akun bank sesuai tanggal jurnal di batas tahun', function (string $anchor, string $currentFiscalYearStart) {
    Carbon::setTestNow(Carbon::parse($anchor . ' 08:00:00'));

    seed(CoaSeeder::class);
    $template = makeMonthlyRecurringTemplate();

    seed(RecurringJournalRunHistorySeeder::class);

    $runs = DB::table('journal_entries')
        ->where('source_type', RecurringJournal::class)
        ->where('source_id', $template->id)
        ->where('status', 'posted')
        ->orderBy('entry_date')
        ->get(['id', 'entry_date']);

    expect($runs)->toHaveCount(DemoCalendar::MONTHS);

    $codes = recurringBankAccountCodesByDate($template->id);
    expect($codes)->toHaveCount(DemoCalendar::MONTHS);

    foreach ($codes as $date => $code) {
        $expected = $date < $currentFiscalYearStart ? '11100' : '11110';

        expect($code)->toBe(
            $expected,
            "Akun bank jurnal {$date} harus berasal dari COA yang berlaku pada tanggal itu ({$expected}).",
        );
    }

    // Nominal dan keseimbangan tiap run tidak berubah karena pemilihan COA.
    foreach ($runs as $run) {
        $totals = DB::table('journal_entry_lines')
            ->where('journal_entry_id', $run->id)
            ->selectRaw('COALESCE(SUM(debit), 0) AS debit, COALESCE(SUM(credit), 0) AS credit')
            ->first();

        expect((float) $totals->debit)->toBe(5000000.0)
            ->and((float) $totals->credit)->toBe(5000000.0);
    }

    // Idempoten: seed kedua tidak menambah run ketika last_run_date sudah di bulan berjalan.
    seed(RecurringJournalRunHistorySeeder::class);

    expect(DB::table('journal_entries')
        ->where('source_type', RecurringJournal::class)
        ->where('source_id', $template->id)
        ->count())->toBe(DemoCalendar::MONTHS);
})->with([
    'jendela mulai Januari (batas di akhir jendela)' => ['2026-01-15', '2026-01-01'],
    'jendela mulai Desember (batas di awal jendela)' => ['2026-12-15', '2026-01-01'],
]);

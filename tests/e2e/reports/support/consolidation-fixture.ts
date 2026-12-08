import { execFileSync } from 'node:child_process';
import { resolveArtisanRunner } from '../../php-runner';

/**
 * Dunia konsolidasi mandiri untuk satu run spec (#1108): induk IDR + anak USD 80%,
 * jurnal posted seimbang di tiap entitas, kurs USD/IDR, dan tiga run konsolidasi
 * (satu untuk dibuat lewat UI, satu baca-saja, satu untuk eliminasi manual).
 * Semua data memakai token unik dan dihapus per id di afterAll; data seed tidak disentuh.
 */
export type ConsolidationFixture = {
    parentId: number;
    parentCode: string;
    parentName: string;
    subId: number;
    subCode: string;
    fiscalYearName: string;
    fiscalYearStart: string;
    readRunUlid: string;
    readRunNumber: string;
    eliminationRunUlid: string;
    eliminationRunNumber: string;
    createAsOfDate: string;
    journalIds: number[];
    exchangeRateIds: number[];
    runIds: number[];
};

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 },
    );
}

function extractJson<T>(raw: string): T {
    const line = raw
        .split('\n')
        .map((l) => l.trim())
        .filter((l) => l.startsWith('{'))
        .pop();

    if (!line) {
        throw new Error(
            `Fixture did not print JSON. Output: ${raw.slice(0, 800)}`,
        );
    }

    return JSON.parse(line) as T;
}

export function createConsolidationFixture(
    token: string,
): ConsolidationFixture {
    const php = [
        `$idr = \\App\\Models\\Currency::where('code', 'IDR')->firstOrFail();`,
        `$usd = \\App\\Models\\Currency::where('code', 'USD')->firstOrFail();`,
        `$fy = \\App\\Models\\FiscalYear::whereHas('coaVersions', fn ($q) => $q->where('status', 'active'))->orderByDesc('start_date')->firstOrFail();`,
        `$coa = $fy->coaVersions()->where('status', 'active')->firstOrFail();`,
        `$acc = fn (string $code) => \\App\\Models\\Account::where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();`,
        `$parent = \\App\\Models\\Company::create(['code' => 'EC-P-${token}', 'name' => 'Induk Konsolidasi ${token}', 'base_currency_id' => $idr->id, 'ownership_percentage' => '100.00', 'consolidation_method' => 'full', 'is_active' => true]);`,
        `$sub = \\App\\Models\\Company::create(['code' => 'EC-S-${token}', 'name' => 'Anak Konsolidasi ${token}', 'base_currency_id' => $usd->id, 'parent_company_id' => $parent->id, 'ownership_percentage' => '80.00', 'consolidation_method' => 'full', 'acquisition_date' => $fy->start_date->toDateString(), 'acquisition_exchange_rate' => '14000.000000', 'is_active' => true]);`,
        `$year = $fy->start_date->format('Y');`,
        `$rateIds = [];`,
        `foreach (['01-01' => '15000.000000', '06-30' => '16000.000000'] as $md => $rate) {`,
        `    $rateIds[] = \\App\\Models\\ExchangeRate::create(['company_id' => $parent->id, 'branch_id' => null, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate_type' => \\App\\Models\\ExchangeRate::TYPE_COMMERCIAL_PSAK10, 'rate' => $rate, 'effective_from' => "$year-$md", 'source' => 'E2E'])->id;`,
        `}`,
        `$admin = \\App\\Models\\User::where('email', config('app.admin'))->firstOrFail();`,
        `$journalIds = [];`,
        `$n = 0;`,
        `$post = function ($company, string $date, array $lines) use ($fy, $acc, $admin, &$journalIds, &$n) {`,
        `    $n++;`,
        `    $entry = \\App\\Models\\JournalEntry::create(['company_id' => $company->id, 'fiscal_year_id' => $fy->id, 'entry_number' => 'EC-${token}-' . $n, 'entry_date' => $date, 'reference' => 'EC-${token}', 'description' => 'Konsolidasi ${token}', 'status' => 'posted', 'journal_type' => 'general', 'branch_id' => null, 'created_by' => $admin->id]);`,
        `    foreach ($lines as [$code, $debit, $credit]) { $entry->lines()->create(['account_id' => $acc($code)->id, 'debit' => $debit, 'credit' => $credit]); }`,
        `    $journalIds[] = $entry->id;`,
        `};`,
        `$post($sub, "$year-01-15", [['11110', '1000.00', '0.00'], ['31000', '0.00', '1000.00']]);`,
        `$post($sub, "$year-03-10", [['11110', '800.00', '0.00'], ['41000', '0.00', '800.00']]);`,
        `$post($sub, "$year-04-10", [['51000', '300.00', '0.00'], ['11110', '0.00', '300.00']]);`,
        `$post($sub, "$year-05-20", [['11110', '100.00', '0.00'], ['21900', '0.00', '100.00']]);`,
        `$post($parent, "$year-01-02", [['11110', '50000000.00', '0.00'], ['31000', '0.00', '50000000.00']]);`,
        `$post($parent, "$year-03-01", [['11110', '2000000.00', '0.00'], ['41000', '0.00', '2000000.00']]);`,
        `$post($parent, "$year-04-01", [['51000', '500000.00', '0.00'], ['11110', '0.00', '500000.00']]);`,
        `$post($parent, "$year-05-20", [['11900', '1600000.00', '0.00'], ['11110', '0.00', '1600000.00']]);`,
        `$action = app(\\App\\Actions\\Consolidation\\RunConsolidationAction::class);`,
        `$make = fn (string $date) => $action->execute(['parent_company_id' => $parent->id, 'fiscal_year_id' => $fy->id, 'as_of_date' => $date, 'reporting_currency_id' => $idr->id, 'notes' => 'E2E ${token}']);`,
        `$read = $make("$year-06-30");`,
        `$elim = $make("$year-06-29");`,
        `echo json_encode([`,
        `    'parentId' => $parent->id, 'parentCode' => $parent->code, 'parentName' => $parent->name,`,
        `    'subId' => $sub->id, 'subCode' => $sub->code,`,
        `    'fiscalYearName' => $fy->name, 'fiscalYearStart' => $fy->start_date->toDateString(),`,
        `    'readRunUlid' => $read->ulid, 'readRunNumber' => $read->run_number,`,
        `    'eliminationRunUlid' => $elim->ulid, 'eliminationRunNumber' => $elim->run_number,`,
        `    'createAsOfDate' => "$year-06-28",`,
        `    'journalIds' => $journalIds, 'exchangeRateIds' => $rateIds, 'runIds' => [$read->id, $elim->id],`,
        `]) . PHP_EOL;`,
    ].join('\n');

    return extractJson<ConsolidationFixture>(runTinker(php));
}

/**
 * Membersihkan dunia fixture langsung dari DB berdasarkan token, sehingga tetap bekerja walau
 * `beforeAll` gagal di tengah jalan (fixture belum sempat dikembalikan). Idempoten.
 */
export function destroyConsolidationFixture(token: string): void {
    const php = [
        `$ids = \\App\\Models\\Company::whereIn('code', ['EC-P-${token}', 'EC-S-${token}'])->pluck('id');`,
        `if ($ids->isEmpty()) { echo "FIXTURE_CLEANED\\n"; return; }`,
        `$runIds = \\App\\Models\\ConsolidationRun::whereIn('parent_company_id', $ids)->pluck('id');`,
        `\\App\\Models\\ConsolidationElimination::whereIn('consolidation_run_id', $runIds)->delete();`,
        `\\App\\Models\\ConsolidationRun::whereIn('id', $runIds)->delete();`,
        `$jeIds = \\App\\Models\\JournalEntry::whereIn('company_id', $ids)->pluck('id');`,
        `\\App\\Models\\JournalEntryLine::whereIn('journal_entry_id', $jeIds)->delete();`,
        `\\App\\Models\\JournalEntry::whereIn('id', $jeIds)->delete();`,
        `\\App\\Models\\ExchangeRate::whereIn('company_id', $ids)->delete();`,
        `\\App\\Models\\DocumentSequence::whereIn('company_id', $ids)->delete();`,
        `\\App\\Models\\Company::whereIn('id', $ids)->whereNotNull('parent_company_id')->delete();`,
        `\\App\\Models\\Company::whereIn('id', $ids)->delete();`,
        `echo "FIXTURE_CLEANED\\n";`,
    ].join('\n');

    const output = runTinker(php);

    // PsySH menelan exception dan tetap exit 0, jadi sukses harus dibuktikan lewat penanda.
    if (!output.includes('FIXTURE_CLEANED')) {
        throw new Error(
            `Consolidation fixture teardown failed for ${token}. Output: ${output.slice(0, 800)}`,
        );
    }
}

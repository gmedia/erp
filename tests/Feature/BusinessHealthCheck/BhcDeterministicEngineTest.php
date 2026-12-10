<?php

use App\DTOs\BusinessHealthCheck\BhcComplianceMetrics;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\DTOs\BusinessHealthCheck\BhcOperationalMetrics;
use App\DTOs\BusinessHealthCheck\BhcWorkforceMetrics;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Services\BusinessHealthCheck\BhcBenchmarkRegistry;
use App\Services\BusinessHealthCheck\BhcDeterministicEngine;
use App\Support\Database\PublicUlidColumn;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class)->group('business-health-check');

const BHC_ENGINE_CODES = [
    'KES-01', 'KES-02', 'KES-03', 'KES-04', 'PRO-01', 'PRO-02', 'PRO-03', 'PRO-04', 'PRO-05',
    'EFI-01', 'EFI-02', 'EFI-03', 'EFI-04', 'EFI-05', 'SOL-01', 'SOL-02', 'SOL-03', 'SOL-04',
    'SDM-01', 'SDM-02', 'SDM-03', 'PAT-01', 'PAT-02', 'PAT-03',
];

function bhcEngine(): BhcDeterministicEngine
{
    return app(BhcDeterministicEngine::class);
}

/**
 * Snapshot dengan seluruh 24 indikator terukur dan sehat.
 *
 * @param  array<string, mixed>  $o
 */
function bhcFullSnap(array $o = []): BhcMetricSnapshot
{
    return bhcSnap($o + [
        'operations' => new BhcOperationalMetrics(
            inventoryValue: '40000.00', averageInventoryValue: '30000.00', stocktakeCount: 1,
            purchaseOrdersDue: 10, purchaseOrdersOnTime: 10,
        ),
        'workforce' => new BhcWorkforceMetrics(
            payrollRunCost: '10000.00', payrollRunCount: 1, payrollBaseSalary: '8000.00', payrollOvertimeAmount: '400.00',
            attendanceExpectedDays: 20, attendanceAttendedDays: 20,
        ),
        'compliance' => new BhcComplianceMetrics(taxDocumentCount: 5, billsDue: 10, billsPaidOnTime: 10, priorJournalEntries: 3),
    ]);
}

/** Snapshot perusahaan jasa murni: tanpa HPP, persediaan, aset tetap, dan pengadaan. */
function bhcServiceSnap(array $o = []): BhcMetricSnapshot
{
    return bhcSnap($o + ['cogs' => '0.00', 'comparisonCogs' => '0.00']);
}

/** Snapshot buruk di semua sisi. */
function bhcCriticalSnap(): BhcMetricSnapshot
{
    return bhcFullSnap([
        'cash' => '0.00', 'currentAssets' => '1000.00', 'currentLiabilities' => '90000.00', 'totalLiabilities' => '400000.00',
        'equity' => '-50000.00', 'revenue' => '100000.00', 'cogs' => '99000.00', 'operatingExpense' => '60000.00',
        'netIncome' => '-70000.00', 'cashInflow' => '10000.00', 'cashOutflow' => '90000.00',
        'comparisonNetIncome' => '20000.00', 'comparisonNetCashFlow' => '40000.00', 'averageDailyCashOutflow' => '3000.00',
        'receivablesTotal' => '120000.00', 'receivablesOverdue30' => '90000.00', 'payablesTotal' => '50000.00',
        'payablesOverdue30' => '40000.00', 'previousMonthClosed' => false, 'cashAccountsTotal' => 4, 'cashAccountsReconciled' => 0,
        'fixedAssetsNetBookValue' => '2000.00', 'budgetRevenueTarget' => '300000.00',
        'operations' => new BhcOperationalMetrics(
            inventoryValue: '100000.00', averageInventoryValue: '200000.00', atRiskInventoryValue: '60000.00',
            stocktakeVarianceValue: '30000.00', stocktakeCount: 1, purchaseOrdersDue: 10, purchaseOrdersOnTime: 2,
        ),
        'workforce' => new BhcWorkforceMetrics(
            payrollRunCost: '70000.00', payrollRunCount: 1, payrollBaseSalary: '10000.00', payrollOvertimeAmount: '8000.00',
            attendanceExpectedDays: 20, attendanceAttendedDays: 10,
        ),
        'compliance' => new BhcComplianceMetrics(
            draftTaxInvoicesOverdue: 8, taxDocumentCount: 9, billsDue: 10, billsPaidOnTime: 2,
            trialBalanceDifference: '150.00', priorDraftJournalEntries: 4, priorJournalEntries: 20,
        ),
    ]);
}

function bhcWeightSum(array $payload): string
{
    $sum = '0.00';
    foreach ($payload['dimensions_payload'] as $d) {
        $sum = bcadd($sum, $d['effective_weight'], 2);
    }

    return $sum;
}

function bhcDimension(array $payload, string $key): array
{
    return Arr::first($payload['dimensions_payload'], fn (array $d): bool => $d['key'] === $key);
}

it('mengevaluasi perusahaan sehat penuh sebagai very_healthy dengan 24 indikator dan 6 dimensi', function (): void {
    $p = bhcEngine()->evaluateSnapshot(bhcFullSnap(), locale: 'id');

    expect($p['health_grade'])->toBe('very_healthy')
        ->and(bccomp($p['overall_score'], '80.00', 2))->toBeGreaterThanOrEqual(0)
        ->and($p['data_completeness_pct'])->toBe('100.00')
        ->and($p['narrative_source'])->toBe('deterministic')
        ->and($p['industry_benchmark_profile'])->toBe('general_trading')
        ->and($p['previous_overall_score'])->toBeNull()
        ->and($p['vs_previous_score'])->toBeNull()
        ->and($p['dimensions_payload'])->toHaveCount(6)
        ->and(array_column($p['dimensions_payload'], 'base_weight'))->toBe(['20.00', '20.00', '15.00', '15.00', '15.00', '15.00'])
        ->and(bhcWeightSum($p))->toBe('100.00')
        ->and($p['priority_recommendations'])->toBe([]);

    $codes = [];
    foreach ($p['dimensions_payload'] as $d) {
        expect($d['included_in_overall'])->toBeTrue();
        foreach ($d['indicators'] as $i) {
            $codes[] = $i['code'];
            expect($i['target_benchmark'])->not->toBe('')->and($i['label'])->not->toBe('');
        }
    }
    expect($codes)->toBe(BHC_ENGINE_CODES)
        ->and($p['executive_summary']['positive_highlights'])->not->toBeEmpty()
        ->and($p['executive_summary']['warning_highlights'])->toBe([]);
});

it('mengevaluasi perusahaan kritis sebagai critical dengan rekomendasi prioritas terurut', function (): void {
    $p = bhcEngine()->evaluateSnapshot(bhcCriticalSnap(), locale: 'en');

    expect($p['health_grade'])->toBe('critical')
        ->and(bccomp($p['overall_score'], '40.00', 2))->toBeLessThan(0)
        ->and($p['executive_summary']['warning_highlights'])->not->toBeEmpty()
        ->and($p['executive_summary']['narrative'])->toContain('critical');

    $recs = $p['priority_recommendations'];
    expect($recs)->not->toBeEmpty()->and($recs[0]['priority_level'])->toBe('high');
    $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
    $levels = array_map(fn (array $r): int => $rank[$r['priority_level']], $recs);
    $sorted = $levels;
    sort($sorted);
    expect($levels)->toBe($sorted);
    foreach ($recs as $r) {
        expect(array_keys($r))->toBe(['priority_level', 'dimension_key', 'indicator_code', 'current_value', 'score', 'title', 'action_detail', 'target_benchmark'])
            ->and($r['title'])->not->toBe('')->and($r['action_detail'])->not->toBe('');
    }
});

it('memetakan batas grade 80, 70, 60, dan 40 secara inklusif', function (): void {
    $engine = bhcEngine();
    $map = [
        '100.00' => 'very_healthy', '80.00' => 'very_healthy', '79.99' => 'healthy', '70.00' => 'healthy',
        '69.99' => 'fair', '60.00' => 'fair', '59.99' => 'watch', '40.00' => 'watch', '39.99' => 'critical', '0.00' => 'critical',
    ];
    foreach ($map as $score => $grade) {
        expect($engine->gradeFor($score))->toBe($grade, "skor {$score}");
    }
});

it('menghitung selisih terhadap skor sebelumnya dan narasi tren naik, turun, stabil, serta tanpa pembanding', function (): void {
    $snap = bhcFullSnap();
    $base = bhcEngine()->evaluateSnapshot($snap, locale: 'id');
    $overall = $base['overall_score'];

    $up = bhcEngine()->evaluateSnapshot($snap, previousOverallScore: bcsub($overall, '5.00', 2), locale: 'id');
    $down = bhcEngine()->evaluateSnapshot($snap, previousOverallScore: bcadd($overall, '3.50', 2), locale: 'id');
    $same = bhcEngine()->evaluateSnapshot($snap, previousOverallScore: $overall, locale: 'id');

    expect($up['vs_previous_score'])->toBe('5.00')->and($up['previous_overall_score'])->toBe(bcsub($overall, '5.00', 2))
        ->and($up['executive_summary']['narrative'])->toContain('naik 5,00 poin')
        ->and($down['vs_previous_score'])->toBe('-3.50')
        ->and($down['executive_summary']['narrative'])->toContain('turun 3,50 poin')
        ->and($same['vs_previous_score'])->toBe('0.00')
        ->and($same['executive_summary']['narrative'])->toContain('stabil')
        ->and($base['executive_summary']['narrative'])->toContain('Belum ada pemeriksaan sebelumnya');
});

it('mengecualikan dimensi efisiensi pada perusahaan jasa tanpa persediaan dan meredistribusikan bobot secara adil', function (): void {
    $p = bhcEngine()->evaluateSnapshot(bhcServiceSnap(), locale: 'id');
    $d3 = bhcDimension($p, 'efficiency');

    expect($d3['included_in_overall'])->toBeFalse()
        ->and($d3['score'])->toBeNull()
        ->and($d3['effective_weight'])->toBe('0.00')
        ->and($d3['measurable_indicators'])->toBe(0)
        ->and(bhcWeightSum($p))->toBe('100.00')
        ->and(bhcDimension($p, 'liquidity')['effective_weight'])->toBe('23.53')
        ->and(bhcDimension($p, 'profitability')['effective_weight'])->toBe('23.53')
        ->and(bhcDimension($p, 'solvency')['effective_weight'])->toBe('17.65')
        ->and(bhcDimension($p, 'hr')['effective_weight'])->toBe('17.65')
        ->and(bhcDimension($p, 'compliance')['effective_weight'])->toBe('17.64');

    foreach (['EFI-01', 'EFI-04', 'EFI-05'] as $code) {
        $i = Arr::first($d3['indicators'], fn (array $x): bool => $x['code'] === $code);
        expect($i['status'])->toBe('not_applicable')->and($i['score'])->toBeNull();
    }

    // Skor keseluruhan = rata-rata tertimbang dimensi aktif saja (D3 tidak menjatuhkan skor).
    $weighted = '0';
    $base = '0';
    foreach ($p['dimensions_payload'] as $d) {
        if ($d['included_in_overall']) {
            $weighted = bcadd($weighted, bcmul($d['score'], $d['base_weight'], 4), 4);
            $base = bcadd($base, $d['base_weight'], 2);
        }
    }
    expect($base)->toBe('85.00')
        ->and($p['overall_score'])->toBe(bcadd(bcdiv($weighted, $base, 6), '0.005', 2))
        ->and($p['health_grade'])->toBe('very_healthy')
        ->and($p['executive_summary']['narrative'])->not->toContain('business_health_check.');
});

it('melaporkan kelengkapan data perusahaan jasa terhadap seluruh indikator yang berlaku', function (): void {
    $p = bhcEngine()->evaluateSnapshot(bhcServiceSnap(), locale: 'en');
    $measurable = array_sum(array_column($p['dimensions_payload'], 'measurable_indicators'));

    expect($p['data_completeness_pct'])->toBe(bcadd(bcdiv(bcmul((string) $measurable, '100', 6), '24', 6), '0.005', 2))
        ->and(bccomp($p['data_completeness_pct'], '100.00', 2))->toBeLessThan(0)
        ->and(bccomp($p['data_completeness_pct'], '0.00', 2))->toBeGreaterThan(0);
});

it('menjaga dimensi solvabilitas tetap aktif pada laporan cabang dengan SOL-01 struktural tidak tersedia', function (): void {
    $branch = bhcEngine()->evaluateSnapshot(bhcFullSnap(['branchId' => 7, 'equity' => null]), locale: 'id');
    $d4 = bhcDimension($branch, 'solvency');
    $sol01 = Arr::first($d4['indicators'], fn (array $i): bool => $i['code'] === 'SOL-01');

    expect($sol01['status'])->toBe('not_applicable')
        ->and($sol01['value_label'])->toBe(trans('business_health_check.statuses.not_applicable', [], 'id'))
        ->and($sol01['metadata']['reason'])->toBe('branch_equity_not_recorded')
        ->and($d4['included_in_overall'])->toBeTrue()
        ->and($d4['measurable_indicators'])->toBe(3)
        ->and($d4['active_weight_coverage_pct'])->toBe('70.00')
        ->and($d4['effective_weight'])->toBe('15.00')
        ->and($branch['data_completeness_pct'])->toBe('100.00') // 23 dari 23 indikator yang berlaku pada cabang
        ->and(bhcWeightSum($branch))->toBe('100.00');

    // Pada tingkat perusahaan, SOL-01 yang tak terukur (ekuitas 0 tanpa utang) tetap mengurangi kelengkapan.
    $company = bhcEngine()->evaluateSnapshot(bhcFullSnap(['equity' => '0.00', 'totalLiabilities' => '0.00']), locale: 'id');
    expect($company['data_completeness_pct'])->toBe('95.83'); // 23 dari 24
});

it('aman terhadap pembagi nol pada perusahaan baru tanpa jurnal dan data apa pun', function (): void {
    $empty = bhcSnap([
        'hasLedgerData' => false, 'cash' => '0.00', 'currentAssets' => '0.00', 'totalAssets' => '0.00', 'openingTotalAssets' => '0.00',
        'averageTotalAssets' => '0.00', 'currentLiabilities' => '0.00', 'totalLiabilities' => '0.00', 'equity' => '0.00',
        'revenue' => '0.00', 'cogs' => '0.00', 'operatingExpense' => '0.00', 'depreciationExpense' => '0.00', 'payrollExpense' => '0.00',
        'netIncome' => '0.00', 'cashInflow' => '0.00', 'cashOutflow' => '0.00', 'hasComparison' => false,
        'comparisonRevenue' => '0.00', 'comparisonCogs' => '0.00', 'comparisonNetIncome' => '0.00', 'comparisonNetCashFlow' => '0.00',
        'cashOutflow90Days' => '0.00', 'averageDailyCashOutflow' => '0.00', 'receivablesTotal' => '0.00', 'receivablesOverdue30' => '0.00',
        'payablesTotal' => '0.00', 'payablesOverdue30' => '0.00', 'activeEmployees' => 0, 'previousMonthClosed' => false,
        'cashAccountsTotal' => 0, 'cashAccountsReconciled' => 0, 'fixedAssetsGrossCost' => '0.00', 'fixedAssetsNetBookValue' => '0.00',
        'budgetRevenueTarget' => null,
    ]);

    foreach (['id', 'en'] as $locale) {
        $p = bhcEngine()->evaluateSnapshot($empty, previousOverallScore: '55.00', locale: $locale);

        expect($p['overall_score'])->toBe('0.00')
            ->and($p['data_completeness_pct'])->toBe('0.00')
            ->and($p['vs_previous_score'])->toBe('-55.00')
            ->and(bhcWeightSum($p))->toBe('0.00')
            ->and($p['priority_recommendations'])->toBe([])
            ->and($p['executive_summary']['narrative'])->not->toBe('')->and($p['executive_summary']['narrative'])->not->toContain('business_health_check.')
            ->and(array_column($p['dimensions_payload'], 'included_in_overall'))->each->toBeFalse();
    }
});

it('melokalisasi narasi, highlight, rekomendasi, dan rincian indikator tanpa kunci terjemahan mentah', function (): void {
    $en = bhcEngine()->evaluateSnapshot(bhcCriticalSnap(), locale: 'en');
    $id = bhcEngine()->evaluateSnapshot(bhcCriticalSnap(), locale: 'id');

    expect($en['executive_summary']['narrative'])->not->toBe($id['executive_summary']['narrative'])
        ->and($en['executive_summary']['narrative'])->toContain('Business health')
        ->and($id['executive_summary']['narrative'])->toContain('Kesehatan bisnis')
        ->and($en['priority_recommendations'][0]['title'])->not->toBe($id['priority_recommendations'][0]['title'])
        ->and($en['priority_recommendations'])->toHaveCount(count($id['priority_recommendations']));

    foreach ([$en, $id] as $payload) {
        expect(json_encode($payload, JSON_UNESCAPED_UNICODE))->not->toContain('business_health_check.');
        foreach ($payload['dimensions_payload'] as $d) {
            expect($d['label'])->not->toBe('')->and($d['narrative'])->not->toBe('')->and($d['profile_note'])->not->toBe('');
        }
    }

    // Locale bawaan aplikasi dipakai bila parameter locale kosong.
    app()->setLocale('id');
    expect(bhcEngine()->evaluateSnapshot(bhcCriticalSnap())['executive_summary']['narrative'])->toContain('Kesehatan bisnis');
});

it('menyediakan terjemahan lengkap id dan en untuk 24 indikator, 6 dimensi, dan 4 profil dengan kunci identik', function (): void {
    $registry = new BhcBenchmarkRegistry;
    $files = [
        'en' => require lang_path('en/business_health_check.php'),
        'id' => require lang_path('id/business_health_check.php'),
    ];

    expect(array_keys(Arr::dot($files['en'])))->toBe(array_keys(Arr::dot($files['id'])))
        ->and($registry->indicatorCodes())->toBe(BHC_ENGINE_CODES)
        ->and($registry->profiles())->toBe(['general_trading', 'professional_services', 'manufacturing', 'retail']);

    foreach ($files as $locale => $lang) {
        foreach (BHC_ENGINE_CODES as $code) {
            foreach (['label', 'benchmark', 'positive', 'warning', 'action_title', 'action_detail'] as $field) {
                expect($lang['indicators'][$code][$field] ?? '')->not->toBe('', "{$locale} {$code}.{$field}");
            }
            expect($registry->targetBenchmark($code, 'general_trading', $locale))->not->toBe('')->not->toContain(':');
        }
        foreach (['liquidity', 'profitability', 'efficiency', 'solvency', 'hr', 'compliance'] as $dimension) {
            expect($lang['dimensions'][$dimension]['name'])->not->toBe('');
            foreach ($registry->profiles() as $profile) {
                expect($registry->profileNote($dimension, $profile, $locale))->not->toBe('');
            }
        }
        foreach ($registry->profiles() as $profile) {
            expect($registry->profileName($profile, $locale))->not->toBe('')->and($registry->profileDescription($profile, $locale))->not->toBe('');
        }
        expect(json_encode($lang))->not->toMatch('/dummy|sample|lorem/i');
    }
});

it('menyesuaikan tolok ukur untuk keempat profil industri dan ambang skor tetap selaras dengan targetnya', function (): void {
    $registry = new BhcBenchmarkRegistry;

    expect($registry->targetBenchmark('PRO-01', 'general_trading', 'en'))->toContain('25%')
        ->and($registry->targetBenchmark('PRO-01', 'professional_services', 'en'))->toContain('50%')
        ->and($registry->targetBenchmark('PRO-01', 'retail', 'en'))->toContain('20%')
        ->and($registry->targetBenchmark('PRO-01', 'manufacturing', 'id'))->toContain('25%')
        ->and($registry->targetBenchmark('EFI-01', 'retail', 'en'))->toContain('40')
        ->and($registry->targetBenchmark('EFI-01', 'manufacturing', 'en'))->toContain('60')
        ->and($registry->targetBenchmark('KES-02', 'retail', 'id'))->toContain('1,2x')
        ->and($registry->targetBenchmark('KES-02', 'retail', 'en'))->toContain('1.2x')
        ->and($registry->targetBenchmark('SDM-01', 'professional_services', 'en'))->toContain('50%')
        ->and($registry->targetBenchmark('XXX-99', 'retail', 'en'))->toBe('')
        ->and($registry->isValid('retail'))->toBeTrue()
        ->and($registry->isValid('mining'))->toBeFalse()
        ->and($registry->normalize('mining'))->toBe('general_trading')
        ->and($registry->normalize(null))->toBe('general_trading')
        ->and($registry->formatNumber('1234567.50', 'id'))->toBe('1.234.567,50')
        ->and($registry->formatNumber('-1234.5', 'en'))->toBe('-1,234.5');

    foreach ($registry->profiles() as $profile) {
        $p = bhcEngine()->evaluateSnapshot(bhcFullSnap(), $profile, null, 'en');
        $pro01 = Arr::first(bhcDimension($p, 'profitability')['indicators'], fn (array $i): bool => $i['code'] === 'PRO-01');
        expect($p['industry_benchmark_profile'])->toBe($profile)
            ->and($pro01['target_benchmark'])->toBe($registry->targetBenchmark('PRO-01', $profile, 'en'));
    }

    expect(bhcEngine()->evaluateSnapshot(bhcFullSnap(), 'mining', null, 'en')['industry_benchmark_profile'])->toBe('general_trading');
});

it('tidak menyisipkan batasan kuota ataupun pesan upsell pada keluaran', function (): void {
    foreach (['id', 'en'] as $locale) {
        $json = json_encode(bhcEngine()->evaluateSnapshot(bhcCriticalSnap(), locale: $locale), JSON_UNESCAPED_UNICODE);
        expect($json)->not->toMatch('/premium|upgrade|kuota|quota/i');
    }
});

it('menyelesaikan evaluasi end-to-end dari BhcMetricContext pada database ter-seed dalam kurang dari 500ms', function (): void {
    $this->seed(CoaSeeder::class);
    Company::query()->update(['is_default' => false]);
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $acc = fn (string $code): Account => Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();

    $post = function (string $date, string $debit, string $credit, string $amount) use ($company, $branch, $coa, $acc): void {
        static $n = 0;
        $id = DB::table('journal_entries')->insertGetId([
            'ulid' => PublicUlidColumn::generate(),
            'company_id' => $company->id, 'branch_id' => $branch->id, 'fiscal_year_id' => $coa->fiscal_year_id,
            'entry_number' => 'JV-BHCE-' . (++$n), 'entry_date' => $date, 'description' => 'Penjualan harian',
            'status' => 'posted', 'journal_type' => 'general', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('journal_entry_lines')->insert([
            ['journal_entry_id' => $id, 'account_id' => $acc($debit)->id, 'branch_id' => $branch->id, 'debit' => $amount, 'credit' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['journal_entry_id' => $id, 'account_id' => $acc($credit)->id, 'branch_id' => $branch->id, 'debit' => 0, 'credit' => $amount, 'created_at' => now(), 'updated_at' => now()],
        ]);
    };
    foreach (range(1, 28) as $day) {
        $date = sprintf('2026-03-%02d', $day);
        $post($date, '11110', '41000', '1500000.00');
        $post($date, '51000', '11110', '600000.00');
        $post($date, '52100', '11110', '250000.00');
    }
    $post('2026-02-10', '11110', '41000', '9000000.00');

    $engine = app(BhcDeterministicEngine::class);
    $started = microtime(true);
    $p = $engine->evaluate($company->id, null, '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28', 'general_trading', null, 'id');
    $elapsedMs = (microtime(true) - $started) * 1000;

    expect($elapsedMs)->toBeLessThan(500)
        ->and($p['dimensions_payload'])->toHaveCount(6)
        ->and(bhcWeightSum($p))->toBe('100.00')
        ->and($p['executive_summary']['narrative'])->not->toBe('')
        ->and(['very_healthy', 'healthy', 'fair', 'watch', 'critical'])->toContain($p['health_grade'])
        ->and(bccomp($p['data_completeness_pct'], '0.00', 2))->toBeGreaterThan(0);
});

/**
 * @param  array<string, mixed>  $o
 * @return array<string, array<string, mixed>> indikator berdasarkan kode
 */
function bhcIndicatorsOf(array $o, string $profile, string $locale = 'en'): array
{
    $p = bhcEngine()->evaluateSnapshot(bhcFullSnap($o), $profile, null, $locale);
    $all = [];
    foreach ($p['dimensions_payload'] as $d) {
        foreach ($d['indicators'] as $i) {
            $all[$i['code']] = $i;
        }
    }
    $all['_payload'] = $p;

    return $all;
}

it('menilai PRO-01 dan SDM-01 jasa profesional dengan ambang profil, bukan ambang dasar perdagangan umum', function (): void {
    // Laba kotor 30% (cogs 70k) dan beban gaji 40% dari pendapatan 100k.
    $o = ['cogs' => '70000.00', 'payrollExpense' => '40000.00'];
    $services = bhcIndicatorsOf($o, 'professional_services');
    $trading = bhcIndicatorsOf($o, 'general_trading');
    $retail = bhcIndicatorsOf($o, 'retail');

    expect($services['PRO-01']['raw_value'])->toBe('30.00')
        ->and($services['PRO-01']['status'])->toBe('watch') // jauh di bawah target >= 50%
        ->and($services['PRO-01']['target_benchmark'])->toContain('50%')
        ->and($trading['PRO-01']['status'])->toBe('healthy') // target >= 25%
        ->and($retail['PRO-01']['status'])->toBe('very_healthy')
        ->and($services['SDM-01']['raw_value'])->toBe('40.00')
        ->and($services['SDM-01']['status'])->toBe('healthy') // 40% masih di dalam target <= 50%
        ->and($services['SDM-01']['target_benchmark'])->toContain('50%')
        ->and($trading['SDM-01']['status'])->toBe('watch') // di atas target <= 25%
        ->and($retail['SDM-01']['status'])->toBe('watch'); // target <= 15%

    expect($services['_payload']['executive_summary']['warning_highlights'])->not->toContain($services['SDM-01']['value_label'] . ' of revenue')
        ->and(collect($services['_payload']['priority_recommendations'])->pluck('indicator_code')->all())->not->toContain('SDM-01')->toContain('PRO-01');
});

it('tidak menyorot SDM-01 retail 22% sebagai positif dan tidak merekomendasikan manufaktur yang memenuhi targetnya', function (): void {
    $retail = bhcIndicatorsOf(['payrollExpense' => '22000.00'], 'retail');
    $sdm = $retail['SDM-01'];
    expect($sdm['raw_value'])->toBe('22.00')->and($sdm['status'])->toBe('needs_attention')->and($sdm['target_benchmark'])->toContain('15%');
    expect(collect($retail['_payload']['executive_summary']['positive_highlights'])->filter(fn (string $t): bool => str_contains($t, 'Labor cost')))->toBeEmpty();

    // EFI-01 = 50 hari (persediaan rata-rata 30k x 31 hari / HPP 18.6k) dan SOL-01 = 1,20x: keduanya memenuhi target manufaktur.
    $o = ['cogs' => '18600.00', 'totalLiabilities' => '360000.00', 'equity' => '300000.00'];
    $mfg = bhcIndicatorsOf($o, 'manufacturing');
    $trading = bhcIndicatorsOf($o, 'general_trading');
    expect($mfg['EFI-01']['raw_value'])->toBe('50.00')
        ->and($mfg['EFI-01']['status'])->toBe('healthy')
        ->and($mfg['EFI-01']['target_benchmark'])->toContain('60')
        ->and($trading['EFI-01']['status'])->toBe('needs_attention')
        ->and($mfg['SOL-01']['raw_value'])->toBe('1.20')
        ->and($mfg['SOL-01']['status'])->toBe('healthy')
        ->and($mfg['SOL-01']['target_benchmark'])->toContain('1.5x')
        ->and($trading['SOL-01']['status'])->toBe('needs_attention');
    $codes = collect($mfg['_payload']['priority_recommendations'])->pluck('indicator_code')->all();
    expect($codes)->not->toContain('EFI-01')->not->toContain('SOL-01');
});

it('menjaga invarian KES-03 (DSO dan umur piutang) serta EFI-05 (tanpa opname) saat profil dinilai ulang', function (): void {
    // DSO 3,1 hari memenuhi target retail (<= 7) tetapi 30% piutang lewat 30 hari melanggar target overdue (< 10%).
    $kes03 = bhcIndicatorsOf(['receivablesTotal' => '10000.00', 'receivablesOverdue30' => '3000.00'], 'retail')['KES-03'];
    expect($kes03['status'])->toBeIn(['needs_attention', 'watch']);

    $efi05 = bhcIndicatorsOf(['operations' => new BhcOperationalMetrics(
        inventoryValue: '40000.00', averageInventoryValue: '30000.00', purchaseOrdersDue: 10, purchaseOrdersOnTime: 10,
    )], 'retail')['EFI-05'];
    expect($efi05['metadata']['no_stocktake_in_period'])->toBeTrue()->and($efi05['status'])->toBe('healthy')->and($efi05['score'])->toBe('80.00');
});

it('menormalisasi seluruh indikator menjadi not_applicable dan memakai narasi no_data tanpa data buku besar', function (): void {
    $empty = bhcSnap([
        'hasLedgerData' => false, 'cash' => '0.00', 'currentAssets' => '0.00', 'currentLiabilities' => '0.00', 'totalLiabilities' => '0.00',
        'equity' => '0.00', 'revenue' => '0.00', 'cogs' => '0.00', 'operatingExpense' => '0.00', 'netIncome' => '0.00',
        'cashInflow' => '0.00', 'cashOutflow' => '0.00', 'averageDailyCashOutflow' => '0.00', 'receivablesTotal' => '0.00',
        'payablesTotal' => '0.00', 'activeEmployees' => 0, 'previousMonthClosed' => false, 'cashAccountsTotal' => 0,
        'cashAccountsReconciled' => 0, 'fixedAssetsGrossCost' => '0.00', 'fixedAssetsNetBookValue' => '0.00', 'budgetRevenueTarget' => null,
    ]);

    foreach (['id', 'en'] as $locale) {
        $p = bhcEngine()->evaluateSnapshot($empty, 'retail', null, $locale);
        $noData = trans('business_health_check.dimension_narrative.no_data', ['label' => '__L__'], $locale);
        foreach ($p['dimensions_payload'] as $d) {
            expect($d['measurable_indicators'])->toBe(0)
                ->and($d['active_weight_coverage_pct'])->toBe('0.00')
                ->and($d['score'])->toBeNull()
                ->and($d['narrative'])->toBe(str_replace('__L__', $d['label'], $noData));
            foreach ($d['indicators'] as $i) {
                expect($i['status'])->toBe('not_applicable')
                    ->and($i['score'])->toBeNull()
                    ->and($i['raw_value'])->toBeNull()
                    ->and($i['value_label'])->toBe(trans('business_health_check.statuses.not_applicable', [], $locale))
                    ->and($i['metadata']['reason'])->toBe('no_ledger_data');
            }
        }
        expect($p['executive_summary']['positive_highlights'])->toBe([])
            ->and($p['executive_summary']['warning_highlights'])->toBe([])
            ->and($p['priority_recommendations'])->toBe([])
            ->and($p['data_completeness_pct'])->toBe('0.00');
    }
});

it('menyusun highlight dan rekomendasi gramatikal saat indikator berlaku tetapi tanpa nilai mentah', function (): void {
    $snap = bhcFullSnap([
        'equity' => '-50000.00', 'currentLiabilities' => '0.00', 'cash' => '50000.00', 'averageDailyCashOutflow' => '0.00',
        'totalLiabilities' => '400000.00',
    ]);
    foreach (['en', 'id'] as $locale) {
        $p = bhcEngine()->evaluateSnapshot($snap, locale: $locale);
        $json = json_encode($p, JSON_UNESCAPED_UNICODE);
        foreach (['of Critical', 'of Very healthy', 'Sangat sehat pengeluaran', 'Rasio lancar Sangat sehat', 'dari Critical', 'Kritis di atas'] as $broken) {
            expect($json)->not->toContain($broken);
        }
        $sol01 = bhcIndicatorsOf(['equity' => '-50000.00', 'totalLiabilities' => '400000.00'], 'general_trading', $locale)['SOL-01'];
        expect($sol01['raw_value'])->toBeNull()
            ->and($sol01['status'])->toBe('critical')
            ->and($sol01['value_label'])->toBe($locale === 'en' ? 'Equity <= 0' : 'Ekuitas <= 0');
        $warnings = $p['executive_summary']['warning_highlights'];
        expect(collect($warnings)->contains(fn (string $t): bool => str_contains($t, $sol01['value_label'])))->toBeTrue();
        $rec = collect($p['priority_recommendations'])->firstWhere('indicator_code', 'SOL-01');
        expect($rec['current_value'])->toBe($sol01['value_label']);
    }

    $positive = bhcEngine()->evaluateSnapshot($snap, locale: 'en')['executive_summary']['positive_highlights'];
    expect(collect($positive)->contains(fn (string $t): bool => str_contains($t, 'No current liabilities') || str_contains($t, 'No cash outflow')))->toBeTrue();
});

it('mengecualikan dimensi yang hanya sebagian terukur (cakupan bobot < 50%) dengan narasi excluded', function (): void {
    // Jasa murni: hanya EFI-03 (20% bobot) yang terukur pada D3 -> cakupan 20% < 50%.
    $p = bhcEngine()->evaluateSnapshot(bhcServiceSnap([
        'operations' => new BhcOperationalMetrics(purchaseOrdersDue: 5, purchaseOrdersOnTime: 5),
    ]), locale: 'en');
    $d3 = bhcDimension($p, 'efficiency');

    expect($d3['measurable_indicators'])->toBe(1)
        ->and($d3['active_weight_coverage_pct'])->toBe('20.00')
        ->and($d3['included_in_overall'])->toBeFalse()
        ->and($d3['score'])->toBeNull()
        ->and($d3['effective_weight'])->toBe('0.00')
        ->and($d3['narrative'])->toBe(trans('business_health_check.dimension_narrative.excluded', ['label' => $d3['label'], 'measurable' => '1', 'total' => '5'], 'en'))
        ->and($p['executive_summary']['narrative'])->toContain(trans('business_health_check.summary.excluded', ['dimensions' => $d3['label']], 'en'))
        ->and(bhcWeightSum($p))->toBe('100.00');
});

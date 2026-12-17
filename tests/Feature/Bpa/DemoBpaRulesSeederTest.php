<?php

use App\Models\BpaRule;
use App\Models\BpaRuleExecution;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Services\Bpa\BpaActionExecutor;
use App\Services\Bpa\BpaConditionEvaluator;
use App\Support\Webhooks\WebhookEvents;
use Database\Seeders\DemoBpaRulesSeeder;
use Database\Seeders\DemoMasterData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class)->group('bpa-rules');

/**
 * @return array{0: Company, 1: Branch}
 */
function bpaSeederFixtures(): array
{
    $company = Company::query()
        ->orderByDesc('is_default')
        ->orderBy('id')
        ->firstOrFail();
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => DemoMasterData::BRANCH_HEAD_OFFICE,
    ]);

    return [$company, $branch];
}

/**
 * @return array{rules: int, executions: int}
 */
function bpaSeederCounts(int $companyId): array
{
    return [
        'rules' => BpaRule::query()->where('company_id', $companyId)->count(),
        'executions' => BpaRuleExecution::query()->where('company_id', $companyId)->count(),
    ];
}

it('mengisi empat aturan BPA realistis dan riwayat eksekusi pada perusahaan utama', function () {
    [$company, $branch] = bpaSeederFixtures();
    $invoicesBefore = CustomerInvoice::query()->count();
    $salesOrdersBefore = SalesOrder::query()->count();
    $purchaseOrdersBefore = PurchaseOrder::query()->count();
    $journalsBefore = JournalEntry::query()->count();

    $this->seed(DemoBpaRulesSeeder::class);

    $rules = BpaRule::query()->where('company_id', $company->id)->orderBy('priority')->get();

    expect($rules)->toHaveCount(4)
        ->and($rules->pluck('name')->all())->toBe([
            'Notifikasi Faktur Pemasok Bernilai Besar',
            'Peringatan Varians 3-Way Match',
            'Eskalasi Persediaan di Bawah Titik Pesan Ulang',
            'Tindak Lanjut Pesanan Penjualan Terkonfirmasi',
        ])
        ->and($rules->where('is_active', true))->toHaveCount(3)
        ->and($rules->where('is_active', false))->toHaveCount(1)
        ->and($rules->pluck('event_name')->unique()->sort()->values()->all())->toBe(collect([
            WebhookEvents::SALES_ORDER_CONFIRMED,
            WebhookEvents::STOCK_BELOW_REORDER,
            WebhookEvents::SUPPLIER_BILL_CONFIRMED,
            WebhookEvents::SUPPLIER_BILL_MATCH_EXCEPTION,
        ])->sort()->values()->all());

    $stockRule = $rules->firstWhere('event_name', WebhookEvents::STOCK_BELOW_REORDER);

    expect($stockRule?->branch_id)->toBe($branch->id)
        ->and($rules->firstWhere('event_name', WebhookEvents::SUPPLIER_BILL_CONFIRMED)?->branch_id)->toBeNull();

    $evaluator = app(BpaConditionEvaluator::class);
    $executor = app(BpaActionExecutor::class);

    foreach ($rules as $rule) {
        expect($evaluator->validate($rule->conditions_json))->toBeTrue()
            ->and($executor->validateActions($rule->actions_json))->toBeTrue()
            ->and($rule->ulid)->toHaveLength(26);
    }

    $executions = BpaRuleExecution::query()->where('company_id', $company->id)->get();

    expect($executions)->toHaveCount(6)
        ->and($executions->pluck('status')->unique()->sort()->values()->all())->toBe([
            BpaRuleExecution::STATUS_EXECUTED,
            BpaRuleExecution::STATUS_SKIPPED_CONDITIONS,
            BpaRuleExecution::STATUS_SKIPPED_HOP_GUARD,
        ]);

    expect(CustomerInvoice::query()->count())->toBe($invoicesBefore)
        ->and(SalesOrder::query()->count())->toBe($salesOrdersBefore)
        ->and(PurchaseOrder::query()->count())->toBe($purchaseOrdersBefore)
        ->and(JournalEntry::query()->count())->toBe($journalsBefore);
});

it('idempoten saat dijalankan ulang', function () {
    [$company] = bpaSeederFixtures();

    $this->seed(DemoBpaRulesSeeder::class);

    $before = bpaSeederCounts($company->id);
    $ruleUlids = BpaRule::query()->orderBy('id')->pluck('ulid')->all();
    $executionUlids = BpaRuleExecution::query()->orderBy('id')->pluck('ulid')->all();

    $this->seed(DemoBpaRulesSeeder::class);

    expect(bpaSeederCounts($company->id))->toBe($before)
        ->and(BpaRule::query()->orderBy('id')->pluck('ulid')->all())->toBe($ruleUlids)
        ->and(BpaRuleExecution::query()->orderBy('id')->pluck('ulid')->all())->toBe($executionUlids);
});

it('tidak menampilkan penanda terlarang atau merek pada data, UI, panduan, dan sumber baru', function () {
    [$company] = bpaSeederFixtures();

    $this->seed(DemoBpaRulesSeeder::class);

    $visible = [
        BpaRule::query()->where('company_id', $company->id)
            ->get(['name', 'description', 'event_name', 'conditions_json', 'actions_json'])
            ->toJson(),
        BpaRuleExecution::query()->where('company_id', $company->id)
            ->get(['event_name', 'event_idempotency_key', 'subject_type', 'subject_ulid', 'status', 'actions_summary_json', 'error_message'])
            ->toJson(),
    ];

    foreach (['en', 'id'] as $locale) {
        $keys = json_decode((string) file_get_contents(lang_path("{$locale}/bpa_rules.json")), true, 512, JSON_THROW_ON_ERROR);
        $visible[] = implode(' ', array_values(array_filter(
            $keys,
            fn (string $key): bool => str_starts_with($key, 'bpa_rules.ui.'),
            ARRAY_FILTER_USE_KEY,
        )));
    }

    $visible[] = File::get(base_path('docs/user-guide-bpa-rules.md'));
    $visible[] = File::get(database_path('seeders/DemoBpaRulesSeeder.php'));

    foreach ($visible as $text) {
        expect((string) $text)->not->toMatch('/\b(sample|dummy|lorem|contoh|test)\b/i');
    }

    $files = [
        database_path('seeders/menus/bpa-rules.php'),
        database_path('seeders/DemoBpaRulesSeeder.php'),
        lang_path('en/bpa_rules.json'),
        lang_path('id/bpa_rules.json'),
        resource_path('js/pages/bpa-rules/index.tsx'),
        resource_path('js/components/bpa-rules/BpaRuleDialog.tsx'),
        resource_path('js/route-modules/modules/bpa-rules.tsx'),
        base_path('docs/user-guide-bpa-rules.md'),
    ];

    foreach ($files as $file) {
        expect(File::exists($file))->toBeTrue("Berkas {$file} tidak ditemukan")
            ->and(File::get($file))->not->toMatch('/gmedia/i');
    }
});

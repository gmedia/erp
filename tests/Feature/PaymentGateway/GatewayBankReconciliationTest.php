<?php

use App\Actions\PaymentGateway\PrunePaymentWebhookEventsAction;
use App\Actions\PaymentGateway\SyncSubscriptionPaymentSettlementAction;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\PaymentWebhookEvent;
use App\Models\Permission;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('payment-gateways');

/**
 * Dunia uji mandiri: perusahaan default + cabang, COA aktif 2028 (bank 11110, kliring 11130, beban fee 52210),
 * konfigurasi gateway, rekonsiliasi bank in_progress, dan pengguna ber-izin edit rekonsiliasi.
 *
 * @return array<string, mixed>
 */
function gwSettleWorld(string $year = '2028'): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $fiscalYear = FiscalYear::factory()->create(['name' => $year, 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31", 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $accounts = gwSettleAccounts($coa);

    $config = PaymentGatewayConfig::query()->create([
        'company_id' => $company->id,
        'driver' => 'gateway_a',
        'display_label' => 'Pembayaran Otomatis VA & QRIS',
        'credentials_encrypted' => ['api_key' => 'rahasia-kredensial'],
        'webhook_secret_encrypted' => 'rahasia-webhook',
        'supported_channels' => ['virtual_account' => ['BCA']],
        'clearing_account_id' => $accounts['clearing']->id,
        'settlement_bank_account_id' => $accounts['bank']->id,
        'fee_expense_account_id' => $accounts['fee']->id,
    ]);

    $user = createTestUserWithPermissions(['bank_reconciliation', 'bank_reconciliation.edit']);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $company->id, 'branch_id' => $branch->id, 'is_current' => true]);
    Sanctum::actingAs($user, ['*']);

    $reconciliation = gwSettleReconciliation([
        'account_id' => $accounts['bank']->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'in_progress',
        'reconciliation_date' => "{$year}-02-28",
    ]);

    return [
        'company' => $company, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'coa' => $coa, 'config' => $config, 'user' => $user,
        'reconciliation' => $reconciliation, 'customer' => Customer::factory()->create(['branch_id' => $branch->id]),
        ...$accounts,
    ];
}

/**
 * Membuat rekonsiliasi dengan periode deterministik yang tidak pernah tumpang-tindih,
 * sehingga tidak bisa bertabrakan di indeks unik (account_id, period_start, period_end).
 *
 * @param  array<string, mixed>  $attributes
 */
function gwSettleReconciliation(array $attributes = []): BankReconciliation
{
    static $sequence = 0;
    $sequence++;
    $start = Carbon::parse('2000-01-01')->addDays($sequence * 2);

    return BankReconciliation::factory()->create([
        'period_start' => $start->toDateString(),
        'period_end' => $start->copy()->addDay()->toDateString(),
        ...$attributes,
    ]);
}

/**
 * @return array{bank: Account, clearing: Account, fee: Account}
 */
function gwSettleAccounts(CoaVersion $coa): array
{
    $make = fn (string $code, string $type, string $normal) => Account::factory()->create([
        'coa_version_id' => $coa->id, 'code' => $code, 'name' => "Akun {$code}", 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
    ]);

    return [
        'bank' => $make('11110', 'asset', 'debit'),
        'clearing' => $make('11130', 'asset', 'debit'),
        'fee' => $make('52210', 'expense', 'debit'),
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function gwSettleIntent(array $world, string $net, array $overrides = []): PaymentIntent
{
    return PaymentIntent::query()->create([
        'company_id' => $world['config']->company_id,
        'branch_id' => $world['branch']->id,
        'payment_gateway_config_id' => $world['config']->id,
        'customer_id' => $world['customer']->id,
        'merchant_reference' => 'PI-' . strtoupper((string) str()->ulid()),
        'idempotency_key' => (string) str()->ulid(),
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
        'requested_amount' => $net,
        'paid_gross_amount' => $net,
        'gateway_fee_amount' => '0.00',
        'net_settled_amount' => $net,
        'status' => PaymentIntent::STATUS_SUCCEEDED,
        'expires_at' => now()->addDay(),
        'paid_at' => '2028-02-26 10:00:00',
        ...$overrides,
    ]);
}

function gwSettleItem(BankReconciliation $reconciliation, string $credit, string $date = '2028-02-27'): BankReconciliationItem
{
    return BankReconciliationItem::query()->create([
        'bank_reconciliation_id' => $reconciliation->id,
        'transaction_date' => $date,
        'description' => 'Pencairan settlement gateway',
        'debit' => '0.00',
        'credit' => $credit,
        'type' => 'other',
        'is_reconciled' => false,
    ]);
}

/**
 * @param  list<PaymentIntent>  $intents
 * @param  array<string, mixed>  $extra
 */
function gwSettlePost(array $world, BankReconciliationItem $item, array $intents, array $extra = []): TestResponse
{
    return postJson(
        "/api/bank-reconciliations/{$item->bank_reconciliation_id}/items/{$item->id}/match-gateway-batch",
        ['payment_gateway_config' => $world['config']->ulid, 'payment_intents' => array_map(fn (PaymentIntent $i) => $i->ulid, $intents), ...$extra],
    );
}

/**
 * @return array<string, array{debit: string, credit: string}>
 */
function gwSettleJournal(int $journalId): array
{
    return DB::table('journal_entry_lines')
        ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
        ->where('journal_entry_id', $journalId)
        ->orderBy('journal_entry_lines.id')
        ->get(['accounts.code', 'journal_entry_lines.debit', 'journal_entry_lines.credit'])
        ->mapWithKeys(fn ($row) => [$row->code => ['debit' => number_format((float) $row->debit, 2, '.', ''), 'credit' => number_format((float) $row->credit, 2, '.', '')]])
        ->all();
}

describe('pencairan batch T+1', function () {
    test('memposting jurnal 2 kaki saat MDR sudah dipotong di Tahap 1 dan menolkan kliring', function () {
        $world = gwSettleWorld();
        $intents = [gwSettleIntent($world, '500000.00'), gwSettleIntent($world, '300000.00'), gwSettleIntent($world, '200000.00')];
        $item = gwSettleItem($world['reconciliation'], '1000000.00');

        $response = gwSettlePost($world, $item, $intents, ['settlement_batch_ref' => 'BATCH-2028-0001'])->assertOk();

        $journalId = $response->json('data.journal_entry_id');
        expect(gwSettleJournal($journalId))->toBe([
            '11110' => ['debit' => '1000000.00', 'credit' => '0.00'],
            '11130' => ['debit' => '0.00', 'credit' => '1000000.00'],
        ]);

        $item->refresh();
        $bankLine = DB::table('journal_entry_lines')->where('id', $item->journal_entry_line_id)->first();
        expect($item->is_reconciled)->toBeTrue()
            ->and($bankLine->account_id)->toBe($world['bank']->id)
            ->and((string) $bankLine->debit)->toBe('1000000.00');

        foreach ($intents as $intent) {
            $intent->refresh();
            expect($intent->settled_bank_reconciliation_item_id)->toBe($item->id)
                ->and($intent->settlement_journal_entry_id)->toBe($journalId)
                ->and($intent->settlement_batch_ref)->toBe('BATCH-2028-0001');
        }

        expect(DB::table('journal_entries')->where('id', $journalId)->value('status'))->toBe('posted');
    });

    test('memposting jurnal 3 kaki saat MDR batch baru dipotong pada T+1', function () {
        $world = gwSettleWorld();
        $intents = [gwSettleIntent($world, '500000.00'), gwSettleIntent($world, '300000.00'), gwSettleIntent($world, '200000.00')];
        $item = gwSettleItem($world['reconciliation'], '996500.00');

        $response = gwSettlePost($world, $item, $intents)->assertOk();

        expect($response->json('data.additional_fee'))->toBe('3500.00')
            ->and(gwSettleJournal($response->json('data.journal_entry_id')))->toBe([
                '11110' => ['debit' => '996500.00', 'credit' => '0.00'],
                '52210' => ['debit' => '3500.00', 'credit' => '0.00'],
                '11130' => ['debit' => '0.00', 'credit' => '1000000.00'],
            ]);

        expect($item->fresh()->is_reconciled)->toBeTrue();
    });

    test('net_settled_amount nol memakai gross dikurangi fee dan filter jendela paid_at memilih intent', function () {
        $world = gwSettleWorld();
        $inWindow = gwSettleIntent($world, '1000000.00', ['paid_gross_amount' => '1000000.00', 'gateway_fee_amount' => '4000.00', 'net_settled_amount' => '0.00']);
        $outside = gwSettleIntent($world, '777000.00', ['paid_at' => '2028-01-10 09:00:00']);
        $item = gwSettleItem($world['reconciliation'], '996000.00');

        $response = postJson(
            "/api/bank-reconciliations/{$item->bank_reconciliation_id}/items/{$item->id}/match-gateway-batch",
            ['payment_gateway_config' => $world['config']->ulid, 'paid_from' => '2028-02-25', 'paid_to' => '2028-02-27'],
        )->assertOk();

        expect($response->json('data.intent_count'))->toBe(1)
            ->and($response->json('data.clearing_total'))->toBe('996000.00')
            ->and($inWindow->fresh()->settlement_journal_entry_id)->not->toBeNull()
            ->and($outside->fresh()->settlement_journal_entry_id)->toBeNull();
    });

    test('penghapusan item draf tidak mengizinkan pencairan ganda karena settlement_journal_entry_id terisi', function () {
        $world = gwSettleWorld();
        $intent = gwSettleIntent($world, '500000.00');
        $item = gwSettleItem($world['reconciliation'], '500000.00');
        gwSettlePost($world, $item, [$intent])->assertOk();

        DB::table('bank_reconciliation_items')->where('id', $item->id)->delete();

        $intent->refresh();
        expect($intent->settled_bank_reconciliation_item_id)->toBeNull()
            ->and($intent->settlement_journal_entry_id)->not->toBeNull();

        $again = gwSettleItem($world['reconciliation'], '500000.00');
        gwSettlePost($world, $again, [$intent])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'payment_gateway.settlement_intents_invalid');

        expect($again->fresh()->is_reconciled)->toBeFalse();
    });

    test('menolak pencairan bank melebihi saldo kliring dan tidak memposting apa pun', function () {
        $world = gwSettleWorld();
        $intent = gwSettleIntent($world, '1000000.00');
        $item = gwSettleItem($world['reconciliation'], '1000000.01');
        $journalCount = DB::table('journal_entries')->count();

        gwSettlePost($world, $item, [$intent])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'payment_gateway.settlement_exceeds_clearing');

        expect(DB::table('journal_entries')->count())->toBe($journalCount)
            ->and($intent->fresh()->settlement_journal_entry_id)->toBeNull()
            ->and($item->fresh()->is_reconciled)->toBeFalse();
    });

    test('menolak selisih fee tidak wajar kecuali dikonfirmasi eksplisit', function () {
        $world = gwSettleWorld();
        $intent = gwSettleIntent($world, '1000000.00');
        $item = gwSettleItem($world['reconciliation'], '500000.00');

        gwSettlePost($world, $item, [$intent])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'payment_gateway.settlement_fee_variance_too_large');

        gwSettlePost($world, $item, [$intent], ['allow_large_fee_variance' => true])->assertOk();
    });

    test('menolak mutasi bukan kredit masuk, item sudah cocok, dan rekonsiliasi yang sudah selesai', function () {
        $world = gwSettleWorld();
        $intent = gwSettleIntent($world, '100000.00');

        $debitItem = BankReconciliationItem::query()->create([
            'bank_reconciliation_id' => $world['reconciliation']->id, 'transaction_date' => '2028-02-27', 'description' => 'Biaya admin',
            'debit' => '100000.00', 'credit' => '0.00', 'type' => 'bank_charge', 'is_reconciled' => false,
        ]);
        gwSettlePost($world, $debitItem, [$intent])->assertStatus(422)->assertJsonPath('error_code', 'payment_gateway.settlement_item_not_eligible');

        $matched = gwSettleItem($world['reconciliation'], '100000.00');
        $matched->update(['is_reconciled' => true]);
        gwSettlePost($world, $matched, [$intent])->assertStatus(422)->assertJsonPath('error_code', 'payment_gateway.settlement_item_not_eligible');

        $world['reconciliation']->update(['status' => 'completed']);
        $open = gwSettleItem($world['reconciliation'], '100000.00');
        gwSettlePost($world, $open, [$intent])->assertStatus(422)->assertJsonPath('error_code', 'payment_gateway.settlement_item_not_eligible');
    });

    test('menolak intent belum lunas atau milik konfigurasi lain', function () {
        $world = gwSettleWorld();
        $pending = gwSettleIntent($world, '100000.00', ['status' => PaymentIntent::STATUS_AWAITING_PAYMENT]);
        $item = gwSettleItem($world['reconciliation'], '100000.00');

        gwSettlePost($world, $item, [$pending])->assertStatus(422)->assertJsonPath('error_code', 'payment_gateway.settlement_intents_invalid');

        $otherConfig = PaymentGatewayConfig::query()->create([
            'company_id' => $world['company']->id, 'driver' => 'gateway_b', 'display_label' => 'Gateway Kedua',
            'credentials_encrypted' => ['api_key' => 'x'], 'webhook_secret_encrypted' => 'y', 'supported_channels' => [],
            'clearing_account_id' => $world['clearing']->id, 'settlement_bank_account_id' => $world['bank']->id, 'fee_expense_account_id' => $world['fee']->id,
        ]);
        $foreign = gwSettleIntent($world, '100000.00', ['payment_gateway_config_id' => $otherConfig->id]);

        gwSettlePost($world, $item, [$foreign])->assertStatus(422)->assertJsonPath('error_code', 'payment_gateway.settlement_intents_invalid');
    });

    test('rekonsiliasi milik perusahaan lain dijawab 404 seragam sebelum validasi', function () {
        $world = gwSettleWorld();
        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignReconciliation = gwSettleReconciliation([
            'account_id' => $world['bank']->id, 'branch_id' => $foreignBranch->id, 'fiscal_year_id' => $world['fiscalYear']->id, 'status' => 'in_progress',
        ]);
        $item = gwSettleItem($foreignReconciliation, '100000.00');
        $intent = gwSettleIntent($world, '100000.00');

        gwSettlePost($world, $item, [$intent])->assertNotFound();
        // Payload tidak valid pun tetap 404 (bukan 422): tidak ada oracle keberadaan.
        postJson("/api/bank-reconciliations/{$foreignReconciliation->id}/items/{$item->id}/match-gateway-batch", ['payment_intents' => 'bukan-array'])->assertNotFound();

        expect($intent->fresh()->settlement_journal_entry_id)->toBeNull();
    });

    test('konfigurasi gateway milik perusahaan lain dijawab 404', function () {
        $world = gwSettleWorld();
        $foreignCompany = Company::factory()->create();
        $foreignConfig = PaymentGatewayConfig::query()->create([
            'company_id' => $foreignCompany->id, 'driver' => 'gateway_a', 'display_label' => 'Gateway Asing',
            'credentials_encrypted' => ['api_key' => 'x'], 'webhook_secret_encrypted' => 'y', 'supported_channels' => [],
            'clearing_account_id' => $world['clearing']->id, 'settlement_bank_account_id' => $world['bank']->id, 'fee_expense_account_id' => $world['fee']->id,
        ]);
        $item = gwSettleItem($world['reconciliation'], '100000.00');

        postJson(
            "/api/bank-reconciliations/{$item->bank_reconciliation_id}/items/{$item->id}/match-gateway-batch",
            ['payment_gateway_config' => $foreignConfig->ulid, 'paid_from' => '2028-01-01'],
        )->assertNotFound();
    });

    test('me-resolve akun lintas CoaVersion pada tanggal mutasi', function () {
        $world = gwSettleWorld('2027');
        $fiscalYear2028 = FiscalYear::factory()->create(['name' => '2028', 'start_date' => '2028-01-01', 'end_date' => '2028-12-31', 'status' => 'open']);
        $coa2028 = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear2028->id, 'status' => 'active']);
        $next = gwSettleAccounts($coa2028);

        $intent = gwSettleIntent($world, '250000.00');
        $item = gwSettleItem($world['reconciliation'], '250000.00', '2028-02-10');

        $response = gwSettlePost($world, $item, [$intent])->assertOk();

        $accountIds = DB::table('journal_entry_lines')->where('journal_entry_id', $response->json('data.journal_entry_id'))->pluck('account_id')->all();
        expect($accountIds)->toContain($next['bank']->id, $next['clearing']->id)
            ->and($accountIds)->not->toContain($world['bank']->id)
            ->and($accountIds)->not->toContain($world['clearing']->id);
    });
});

describe('isolasi cabang, anti-oracle {item}, dan kliring valas', function () {
    test('{item} milik rekonsiliasi lain atau rekonsiliasi tingkat perusahaan oleh user satu cabang dijawab 404 meski body tidak valid', function () {
        $world = gwSettleWorld();
        $otherReconciliation = gwSettleReconciliation([
            'account_id' => $world['bank']->id, 'branch_id' => $world['branch']->id, 'fiscal_year_id' => $world['fiscalYear']->id, 'status' => 'in_progress',
        ]);
        $foreignItem = gwSettleItem($otherReconciliation, '100000.00');
        $ownItem = gwSettleItem($world['reconciliation'], '100000.00');

        postJson("/api/bank-reconciliations/{$world['reconciliation']->id}/items/{$foreignItem->id}/match-gateway-batch", ['payment_intents' => 'bukan-array'])->assertNotFound();
        postJson("/api/bank-reconciliations/{$world['reconciliation']->id}/items/999999999/match-gateway-batch", ['payment_intents' => 'bukan-array'])->assertNotFound();
        postJson("/api/bank-reconciliations/{$world['reconciliation']->id}/items/abc/match-gateway-batch", [])->assertNotFound();

        $companyLevel = gwSettleReconciliation([
            'account_id' => $world['bank']->id, 'branch_id' => null, 'fiscal_year_id' => $world['fiscalYear']->id, 'status' => 'in_progress',
        ]);
        $companyItem = gwSettleItem($companyLevel, '100000.00');
        $intent = gwSettleIntent($world, '100000.00');

        postJson("/api/bank-reconciliations/{$companyLevel->id}/items/{$companyItem->id}/match-gateway-batch", ['payment_intents' => 'bukan-array'])->assertNotFound();
        gwSettlePost($world, $companyItem, [$intent])->assertNotFound();

        expect($intent->fresh()->settlement_journal_entry_id)->toBeNull()
            ->and($ownItem->fresh()->is_reconciled)->toBeFalse();
    });

    test('filter paid_to saja tanpa paid_from diterima dan user satu cabang hanya menyapu intent cabangnya', function () {
        $world = gwSettleWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $own = gwSettleIntent($world, '400000.00');
        $foreign = gwSettleIntent($world, '600000.00', ['branch_id' => $otherBranch->id]);
        $item = gwSettleItem($world['reconciliation'], '400000.00');

        $response = postJson(
            "/api/bank-reconciliations/{$item->bank_reconciliation_id}/items/{$item->id}/match-gateway-batch",
            ['payment_gateway_config' => $world['config']->ulid, 'paid_to' => '2028-02-27'],
        )->assertOk();

        expect($response->json('data.intent_count'))->toBe(1)
            ->and($response->json('data.clearing_total'))->toBe('400000.00')
            ->and($own->fresh()->settlement_journal_entry_id)->not->toBeNull()
            ->and($foreign->fresh()->settlement_journal_entry_id)->toBeNull();

        // Intent cabang lain yang dipilih eksplisit oleh user satu cabang tidak boleh dicairkan.
        $item2 = gwSettleItem($world['reconciliation'], '600000.00');
        gwSettlePost($world, $item2, [$foreign])->assertStatus(422)->assertJsonPath('error_code', 'payment_gateway.settlement_intents_invalid');

        // paid_to lebih awal dari paid_from tetap ditolak validasi.
        postJson(
            "/api/bank-reconciliations/{$item2->bank_reconciliation_id}/items/{$item2->id}/match-gateway-batch",
            ['payment_gateway_config' => $world['config']->ulid, 'paid_from' => '2028-02-27', 'paid_to' => '2028-02-01'],
        )->assertStatus(422)->assertJsonValidationErrors('paid_to');
    });

    test('pencairan HQ lintas dua cabang mengkredit 11130 per cabang dan menginjeksi kliring antar-cabang 1999-IBC', function () {
        $world = gwSettleWorld();
        $world['user']->employee->permissions()->attach(
            Permission::firstOrCreate(['name' => 'view_all_branches'], ['display_name' => 'View All Branches'])->id,
        );
        $ibc = Account::factory()->create([
            'coa_version_id' => $world['coa']->id, 'code' => '1999-IBC', 'name' => 'Inter-branch clearing', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true,
        ]);
        $branchB = Branch::factory()->create(['company_id' => $world['company']->id]);
        $a = gwSettleIntent($world, '700000.00');
        $b = gwSettleIntent($world, '300000.00', ['branch_id' => $branchB->id]);
        $item = gwSettleItem($world['reconciliation'], '1000000.00');

        $journalId = gwSettlePost($world, $item, [$a, $b])->assertOk()->json('data.journal_entry_id');

        $perBranch = fn (int $accountId) => DB::table('journal_entry_lines')
            ->where('journal_entry_id', $journalId)->where('account_id', $accountId)
            ->selectRaw('branch_id, SUM(credit) AS credit, SUM(debit) AS debit')->groupBy('branch_id')->get()
            ->mapWithKeys(fn ($row) => [(int) $row->branch_id => [number_format((float) $row->debit, 2, '.', ''), number_format((float) $row->credit, 2, '.', '')]])->all();

        expect($perBranch($world['clearing']->id))->toBe([
            $world['branch']->id => ['0.00', '700000.00'],
            $branchB->id => ['0.00', '300000.00'],
        ])->and($perBranch($ibc->id))->toBe([
            $world['branch']->id => ['0.00', '300000.00'],
            $branchB->id => ['300000.00', '0.00'],
        ]);

        $netByBranch = DB::table('journal_entry_lines')->where('journal_entry_id', $journalId)
            ->selectRaw('branch_id, ROUND(SUM(debit) - SUM(credit), 2) AS net')->groupBy('branch_id')->pluck('net', 'branch_id')->map(fn ($n) => (float) $n)->all();
        expect(array_filter($netByBranch))->toBe([]);
    });

    test('pencairan lintas cabang tanpa akun 1999-IBC ditolak 422 bersih dan tidak memposting jurnal', function () {
        $world = gwSettleWorld();
        $world['user']->employee->permissions()->attach(
            Permission::firstOrCreate(['name' => 'view_all_branches'], ['display_name' => 'View All Branches'])->id,
        );
        $branchB = Branch::factory()->create(['company_id' => $world['company']->id]);
        $a = gwSettleIntent($world, '700000.00');
        $b = gwSettleIntent($world, '300000.00', ['branch_id' => $branchB->id]);
        $item = gwSettleItem($world['reconciliation'], '1000000.00');
        $journalCount = DB::table('journal_entries')->count();

        gwSettlePost($world, $item, [$a, $b])->assertStatus(422)->assertJsonPath('error_code', 'payment_gateway.settlement_account_unresolved');

        expect(DB::table('journal_entries')->count())->toBe($journalCount)
            ->and($item->fresh()->is_reconciled)->toBeFalse();
    });

    test('kliring valas memakai saldo jurnal Tahap 1 sehingga 11130 nol tanpa selisih 0,01 IDR', function () {
        $world = gwSettleWorld();
        $stageOne = JournalEntry::factory()->create(['fiscal_year_id' => $world['fiscalYear']->id, 'status' => 'posted', 'entry_date' => '2028-02-26']);
        // Tahap 1 mem-posting kliring dari total valas (100.04 x 15750.33), bukan jumlah komponen yang dibulatkan terpisah.
        DB::table('journal_entry_lines')->insert([
            ['journal_entry_id' => $stageOne->id, 'account_id' => $world['clearing']->id, 'branch_id' => $world['branch']->id, 'debit' => '1575663.01', 'credit' => '0.00', 'created_at' => now(), 'updated_at' => now()],
            ['journal_entry_id' => $stageOne->id, 'account_id' => $world['bank']->id, 'branch_id' => $world['branch']->id, 'debit' => '0.00', 'credit' => '1575663.01', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $receipt = ArReceipt::factory()->confirmed()->create([
            'branch_id' => $world['branch']->id, 'customer_id' => $world['customer']->id, 'fiscal_year_id' => $world['fiscalYear']->id,
            'bank_account_id' => $world['bank']->id, 'journal_entry_id' => $stageOne->id,
        ]);
        $intent = gwSettleIntent($world, '100.04', [
            'exchange_rate' => '15750.330000', 'requested_amount' => '99.02', 'customer_surcharge_amount' => '1.02',
            'paid_gross_amount' => '100.04', 'gateway_fee_amount' => '0.00', 'net_settled_amount' => '100.04', 'ar_receipt_id' => $receipt->id,
        ]);
        $item = gwSettleItem($world['reconciliation'], '1575663.01');

        $response = gwSettlePost($world, $item, [$intent])->assertOk();

        expect($response->json('data.clearing_total'))->toBe('1575663.01')
            ->and($response->json('data.additional_fee'))->toBe('0.00')
            ->and(gwSettleJournal($response->json('data.journal_entry_id')))->toBe([
                '11110' => ['debit' => '1575663.01', 'credit' => '0.00'],
                '11130' => ['debit' => '0.00', 'credit' => '1575663.01'],
            ]);

        $balance = DB::table('journal_entry_lines')->where('account_id', $world['clearing']->id)->selectRaw('ROUND(SUM(debit) - SUM(credit), 2) AS net')->value('net');
        expect((float) $balance)->toBe(0.0);
    });

    test('tanpa jurnal Tahap 1 kliring valas dihitung per komponen dan menolak kuitansi tidak terkonfirmasi', function () {
        $world = gwSettleWorld();
        $intent = gwSettleIntent($world, '100.04', [
            'exchange_rate' => '15750.330000', 'requested_amount' => '99.02', 'customer_surcharge_amount' => '1.02',
            'paid_gross_amount' => '100.04', 'gateway_fee_amount' => '0.00', 'net_settled_amount' => '100.04',
        ]);
        $item = gwSettleItem($world['reconciliation'], '1575663.02');

        gwSettlePost($world, $item, [$intent])->assertOk()->assertJsonPath('data.clearing_total', '1575663.02');

        $voidReceipt = ArReceipt::factory()->create([
            'status' => 'void', 'branch_id' => $world['branch']->id, 'customer_id' => $world['customer']->id,
            'fiscal_year_id' => $world['fiscalYear']->id, 'bank_account_id' => $world['bank']->id,
        ]);
        $voided = gwSettleIntent($world, '100000.00', ['ar_receipt_id' => $voidReceipt->id]);
        $item2 = gwSettleItem($world['reconciliation'], '100000.00');

        gwSettlePost($world, $item2, [$voided])->assertStatus(422)->assertJsonPath('error_code', 'payment_gateway.settlement_intents_invalid');
    });
});

describe('sinkronisasi pembayaran langganan', function () {
    /**
     * @return array{subscription: CustomerSubscription, record: SubscriptionBillingRecord, invoice: CustomerInvoice, intent: PaymentIntent}
     */
    function gwSubscriptionFixture(array $world, string $invoiceStatus = 'paid'): array
    {
        $plan = SubscriptionPlan::factory()->create(['company_id' => $world['company']->id, 'is_active' => true]);
        $subscription = CustomerSubscription::factory()->create([
            'company_id' => $world['company']->id, 'branch_id' => $world['branch']->id, 'customer_id' => $world['customer']->id,
            'subscription_plan_id' => $plan->id, 'status' => 'past_due', 'start_date' => '2028-01-01', 'end_date' => null,
            'next_billing_date' => '2028-04-01',
        ]);
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $world['branch']->id, 'customer_id' => $world['customer']->id, 'fiscal_year_id' => $world['fiscalYear']->id, 'status' => $invoiceStatus,
        ]);
        $record = SubscriptionBillingRecord::factory()->create([
            'company_id' => $world['company']->id, 'branch_id' => $world['branch']->id, 'customer_subscription_id' => $subscription->id,
            'customer_invoice_id' => $invoice->id, 'status' => 'overdue', 'paid_at' => null,
        ]);
        $intent = gwSettleIntent($world, '100000.00', ['customer_invoice_id' => $invoice->id, 'customer_subscription_id' => $subscription->id]);

        return ['subscription' => $subscription, 'record' => $record, 'invoice' => $invoice, 'intent' => $intent];
    }

    test('faktur langganan lunas menandai rekaman paid dan memulihkan past_due tanpa memajukan next_billing_date', function () {
        $world = gwSettleWorld();
        $fixture = gwSubscriptionFixture($world);

        expect(app(SyncSubscriptionPaymentSettlementAction::class)->execute($fixture['intent']))->toBeTrue();

        expect($fixture['record']->fresh()->status)->toBe('paid')
            ->and($fixture['record']->fresh()->paid_at)->not->toBeNull()
            ->and($fixture['subscription']->fresh()->status)->toBe('active')
            ->and($fixture['subscription']->fresh()->next_billing_date->toDateString())->toBe('2028-04-01');

        // Idempoten: panggilan kedua tidak mengubah apa pun.
        expect(app(SyncSubscriptionPaymentSettlementAction::class)->execute($fixture['intent']))->toBeTrue()
            ->and($fixture['subscription']->fresh()->next_billing_date->toDateString())->toBe('2028-04-01');
    });

    test('tidak berbuat apa pun bila faktur belum lunas atau intent bukan intent langganan', function () {
        $world = gwSettleWorld();
        $unpaid = gwSubscriptionFixture($world, 'sent');

        expect(app(SyncSubscriptionPaymentSettlementAction::class)->execute($unpaid['intent']))->toBeFalse()
            ->and($unpaid['subscription']->fresh()->status)->toBe('past_due')
            ->and($unpaid['record']->fresh()->status)->toBe('overdue');

        $plain = gwSettleIntent($world, '100000.00');
        expect(app(SyncSubscriptionPaymentSettlementAction::class)->execute($plain))->toBeFalse();
    });
});

describe('pemangkasan webhook event', function () {
    test('hanya menghapus ignored_duplicate dan rejected_signature berusia lebih dari 365 hari', function () {
        $world = gwSettleWorld();

        $make = fn (string $status, int $ageDays) => PaymentWebhookEvent::query()->create([
            'company_id' => $world['company']->id,
            'payment_gateway_config_id' => $world['config']->id,
            'driver' => 'gateway_a',
            'provider_event_id' => 'evt-' . str()->random(14),
            'payload_sha256' => hash('sha256', (string) str()->random(8)),
            'processing_status' => $status,
            'headers_redacted' => [],
            'raw_payload' => ['status' => 'PAID'],
            'received_at' => now()->subDays($ageDays),
        ]);

        $oldDuplicate = $make(PaymentWebhookEvent::STATUS_IGNORED_DUPLICATE, 400);
        $oldRejected = $make(PaymentWebhookEvent::STATUS_REJECTED_SIGNATURE, 366);
        $recentDuplicate = $make(PaymentWebhookEvent::STATUS_IGNORED_DUPLICATE, 100);
        $oldProcessed = $make(PaymentWebhookEvent::STATUS_PROCESSED, 900);
        $oldQuarantined = $make(PaymentWebhookEvent::STATUS_QUARANTINED_PERIOD_CLOSED, 900);

        $deleted = app(PrunePaymentWebhookEventsAction::class)->execute(1);

        expect($deleted)->toBe(2)
            ->and(PaymentWebhookEvent::query()->whereKey($oldDuplicate->id)->exists())->toBeFalse()
            ->and(PaymentWebhookEvent::query()->whereKey($oldRejected->id)->exists())->toBeFalse()
            ->and(PaymentWebhookEvent::query()->whereKey($recentDuplicate->id)->exists())->toBeTrue()
            ->and(PaymentWebhookEvent::query()->whereKey($oldProcessed->id)->exists())->toBeTrue()
            ->and(PaymentWebhookEvent::query()->whereKey($oldQuarantined->id)->exists())->toBeTrue();
    });

    test('terdaftar pada scheduler harian', function () {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'payment-webhook-events:prune'));

        expect($events)->toHaveCount(1)
            ->and($events->first()->expression)->toBe('0 0 * * *');
    });
});

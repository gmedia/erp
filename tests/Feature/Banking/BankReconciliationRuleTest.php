<?php

use App\Models\BankReconciliationRule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('banking');

beforeEach(function () {
    $this->company = Company::factory()->create(['is_default' => true]);
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->user = createTestUserWithPermissions([
        'bank_reconciliation',
        'bank_reconciliation.create',
        'bank_reconciliation.edit',
        'bank_reconciliation.delete',
        'view_all_branches',
    ]);

    Employment::factory()->create([
        'employee_id' => $this->user->employee->id,
        'company_id' => $this->company->id,
        'branch_id' => $this->branch->id,
        'is_current' => true,
    ]);

    Sanctum::actingAs($this->user, ['*']);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function brrPayload(array $overrides = []): array
{
    return [
        'name' => 'Exact reference rule',
        'bank_account_id' => null,
        'priority' => 50,
        'is_active' => true,
        'date_tolerance_days' => 2,
        'amount_tolerance' => '0.50',
        'reference_pattern' => 'INV-2026',
        'description_keyword' => 'setoran',
        'auto_confirm_exact' => false,
        ...$overrides,
    ];
}

test('creates, lists, updates, and deletes a bank reconciliation rule with ULID', function () {
    $created = postJson('/api/bank-reconciliation-rules', brrPayload())
        ->assertCreated()
        ->assertJsonPath('data.name', 'Exact reference rule')
        ->assertJsonPath('data.amount_tolerance', '0.50')
        ->assertJsonPath('data.company_id', $this->company->id)
        ->assertJsonPath('data.bank_account_id', null);

    $ulid = $created->json('data.ulid');
    expect($ulid)->toBeString()->toHaveLength(26);

    getJson('/api/bank-reconciliation-rules')
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $ulid);

    putJson("/api/bank-reconciliation-rules/{$ulid}", [
        'name' => 'Updated rule',
        'date_tolerance_days' => 5,
        'amount_tolerance' => '1',
        'is_active' => false,
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Updated rule')
        ->assertJsonPath('data.date_tolerance_days', 5)
        ->assertJsonPath('data.amount_tolerance', '1.00')
        ->assertJsonPath('data.is_active', false);

    deleteJson("/api/bank-reconciliation-rules/{$ulid}")->assertNoContent();

    expect(BankReconciliationRule::query()->where('ulid', $ulid)->exists())->toBeFalse();
});

test('validates tolerance bounds and decimal precision', function () {
    postJson('/api/bank-reconciliation-rules', brrPayload(['date_tolerance_days' => 31]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('date_tolerance_days');

    postJson('/api/bank-reconciliation-rules', brrPayload(['date_tolerance_days' => -1]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('date_tolerance_days');

    postJson('/api/bank-reconciliation-rules', brrPayload(['amount_tolerance' => '-0.01']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount_tolerance');

    postJson('/api/bank-reconciliation-rules', brrPayload(['amount_tolerance' => '0.001']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount_tolerance');

    // Decimal(18,2) overflow: string 17 digit melewati `max:` karena perbandingan float
    // IEEE-754, lalu meledak di MariaDB (500). Harus ditolak 422 sebelum insert.
    postJson('/api/bank-reconciliation-rules', brrPayload(['amount_tolerance' => '10000000000000000']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount_tolerance');

    // Notasi eksponen (`1e2`) lolos `numeric` tetapi bukan nilai desimal yang sah.
    postJson('/api/bank-reconciliation-rules', brrPayload(['amount_tolerance' => '1e2']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount_tolerance');
});

test('rules are scoped to the active company and hide foreign records', function () {
    $foreignCompany = Company::factory()->create();
    $foreignRule = BankReconciliationRule::factory()->create([
        'company_id' => $foreignCompany->id,
        'name' => 'Foreign rule',
    ]);

    getJson('/api/bank-reconciliation-rules')
        ->assertOk()
        ->assertJsonMissing(['ulid' => $foreignRule->ulid]);

    getJson("/api/bank-reconciliation-rules/{$foreignRule->ulid}")->assertNotFound();

    putJson("/api/bank-reconciliation-rules/{$foreignRule->ulid}", ['name' => 'Hijacked'])
        ->assertNotFound();

    deleteJson("/api/bank-reconciliation-rules/{$foreignRule->ulid}")->assertNotFound();

    expect($foreignRule->refresh()->name)->toBe('Foreign rule');
});

test('rule URLs use ULID and unknown ULIDs return not found', function () {
    $rule = BankReconciliationRule::factory()->create(['company_id' => $this->company->id]);

    getJson("/api/bank-reconciliation-rules/{$rule->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $rule->id);

    getJson('/api/bank-reconciliation-rules/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
});

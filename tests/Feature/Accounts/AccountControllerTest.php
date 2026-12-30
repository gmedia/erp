<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\JournalEntryLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('accounts');

describe('Account API Endpoints', function () {
    beforeEach(function () {
        $user = createTestUserWithPermissions([
            'account',
            'account.create',
            'account.edit',
            'account.delete',
        ]);
        Sanctum::actingAs($user);

        $this->coaVersion = CoaVersion::factory()->create();
    });

    test('index dapat difilter ke akun kas/bank lewat is_cash_flow', function () {
        $cash = Account::factory()->create([
            'coa_version_id' => $this->coaVersion->id,
            'type' => 'asset',
            'is_cash_flow' => true,
        ]);
        Account::factory()->create([
            'coa_version_id' => $this->coaVersion->id,
            'type' => 'asset',
            'is_cash_flow' => false,
        ]);

        $response = getJson("/api/accounts?coa_version_id={$this->coaVersion->id}&is_cash_flow=1");

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cash->id);
    });

    test('index returns accounts for a coa version', function () {
        Account::factory()->count(10)->create([
            'coa_version_id' => $this->coaVersion->id,
        ]);

        $response = getJson("/api/accounts?coa_version_id={$this->coaVersion->id}");

        $response->assertStatus(200)
            ->assertJsonCount(10, 'data')
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'coa_version_id',
                        'parent_id',
                        'code',
                        'name',
                        'type',
                        'sub_type',
                        'normal_balance',
                        'level',
                        'is_active',
                        'is_cash_flow',
                        'description',
                        'created_at',
                        'updated_at',
                    ],
                ],
                'meta',
            ]);
    });

    test('index filters by search code or name', function () {
        Account::factory()->create(['code' => '11000', 'name' => 'Cash', 'coa_version_id' => $this->coaVersion->id]);
        Account::factory()->create(['code' => '12000', 'name' => 'Bank', 'coa_version_id' => $this->coaVersion->id]);

        $response = getJson("/api/accounts?coa_version_id={$this->coaVersion->id}&search=Cash");
        $response->assertJsonCount(1, 'data');
        expect($response->json('data.0.code'))->toBe('11000');

        $response = getJson("/api/accounts?coa_version_id={$this->coaVersion->id}&search=12000");
        $response->assertJsonCount(1, 'data');
        expect($response->json('data.0.name'))->toBe('Bank');
    });

    test('index respects legacy sort_order parameter', function () {
        Account::factory()->create([
            'code' => '20000',
            'name' => 'Zeta Payable',
            'coa_version_id' => $this->coaVersion->id,
        ]);
        Account::factory()->create([
            'code' => '10000',
            'name' => 'Alpha Cash',
            'coa_version_id' => $this->coaVersion->id,
        ]);

        $response = getJson("/api/accounts?coa_version_id={$this->coaVersion->id}&sort_by=name&sort_order=asc");

        $response->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Alpha Cash')
            ->assertJsonPath('data.1.name', 'Zeta Payable');
    });

    test('store creates a new account', function () {
        $payload = [
            'coa_version_id' => $this->coaVersion->id,
            'code' => '11100',
            'name' => 'Petty Cash',
            'type' => 'asset',
            'normal_balance' => 'debit',
            'level' => 1,
            'is_active' => true,
        ];

        $response = postJson('/api/accounts', $payload);

        $response->assertStatus(201);
        assertDatabaseHas('accounts', [
            'code' => '11100',
            'name' => 'Petty Cash',
        ]);
    });

    test('store fails with duplicate code in same version', function () {
        Account::factory()->create(['code' => '11100', 'coa_version_id' => $this->coaVersion->id]);

        $payload = [
            'coa_version_id' => $this->coaVersion->id,
            'code' => '11100',
            'name' => 'Should Fail',
            'type' => 'asset',
            'normal_balance' => 'debit',
            'level' => 1,
        ];

        $response = postJson('/api/accounts', $payload);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    });

    test('the PSAK 118 category is saved on revenue and expense accounts only', function (string $type, ?string $category, bool $valid) {
        $response = postJson('/api/accounts', [
            'coa_version_id' => $this->coaVersion->id,
            'code' => '90000',
            'name' => 'Akun Kategori',
            'type' => $type,
            'normal_balance' => 'debit',
            'level' => 1,
            'income_statement_category' => $category,
        ]);

        if ($valid) {
            $response->assertCreated()->assertJsonPath('data.income_statement_category', $category);
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors(['income_statement_category']);
            assertDatabaseMissing('accounts', ['code' => '90000']);
        }
    })->with([
        'expense' => ['expense', 'financing', true],
        'revenue' => ['revenue', 'investing', true],
        'default' => ['expense', null, true],
        'asset without category' => ['asset', null, true],
        'asset' => ['asset', 'operating', false],
        'liability' => ['liability', 'financing', false],
        'equity' => ['equity', 'operating', false],
        'unknown category' => ['expense', 'other', false],
    ]);

    test('the PSAK 118 category is kept when omitted and cleared when the account leaves profit or loss', function () {
        $account = Account::factory()->create([
            'coa_version_id' => $this->coaVersion->id,
            'type' => 'expense',
            'income_statement_category' => 'income_tax',
        ]);
        $payload = $account->only(['coa_version_id', 'code', 'name', 'type', 'normal_balance', 'level']);

        putJson("/api/accounts/{$account->ulid}", $payload)
            ->assertOk()->assertJsonPath('data.income_statement_category', 'income_tax');
        putJson("/api/accounts/{$account->ulid}", [...$payload, 'type' => 'asset'])
            ->assertOk()->assertJsonPath('data.income_statement_category', null);
    });

    test('update modifies existing account', function () {
        $account = Account::factory()->create(['coa_version_id' => $this->coaVersion->id]);

        $payload = [
            'coa_version_id' => $this->coaVersion->id,
            'code' => 'UPDATED',
            'name' => 'Updated Name',
            'type' => 'liability',
            'normal_balance' => 'credit',
            'level' => 2,
        ];

        $response = putJson("/api/accounts/{$account->id}", $payload);

        $response->assertStatus(200);
        assertDatabaseHas('accounts', [
            'id' => $account->id,
            'code' => 'UPDATED',
            'name' => 'Updated Name',
        ]);
    });

    test('destroy deletes account without dependencies', function () {
        $account = Account::factory()->create(['coa_version_id' => $this->coaVersion->id]);

        $response = deleteJson("/api/accounts/{$account->id}");

        $response->assertStatus(204);
        assertDatabaseMissing('accounts', ['id' => $account->id]);
    });

    test('destroy fails if account has children', function () {
        $parent = Account::factory()->create(['coa_version_id' => $this->coaVersion->id]);
        Account::factory()->create([
            'parent_id' => $parent->id,
            'coa_version_id' => $this->coaVersion->id,
        ]);

        $response = deleteJson("/api/accounts/{$parent->id}");

        $response->assertStatus(422)
            ->assertJsonPath('error_code', 'account.has_child_accounts')
            ->assertJsonPath('message', 'Cannot delete account with child accounts.');
    });

    test('destroy fails if account has journal entries', function () {
        $account = Account::factory()->create(['coa_version_id' => $this->coaVersion->id]);
        JournalEntryLine::factory()->create(['account_id' => $account->id]);

        $response = deleteJson("/api/accounts/{$account->id}");

        $response->assertStatus(422)
            ->assertJsonPath('error_code', 'account.has_journal_entries')
            ->assertJsonPath('message', 'Cannot delete account with journal entries.');
    });

    test('export returns url and filename', function () {
        Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00'));
        Excel::fake();
        Storage::fake('public');

        $response = postJson('/api/accounts/export', [
            'coa_version_id' => $this->coaVersion->id,
            'search' => 'cash',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['url', 'filename']);

        expect($response->json('filename'))->toBe('accounts_export_2026-01-01_10-00-00.xlsx');
        Excel::assertStored('exports/accounts_export_2026-01-01_10-00-00.xlsx', 'public');
        Carbon::setTestNow();
    });
});

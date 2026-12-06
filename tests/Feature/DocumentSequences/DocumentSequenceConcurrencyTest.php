<?php

use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Models\Branch;
use App\Models\DocumentSequence;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('document-sequences');

/**
 * Membuat definisi nomor dokumen (period_key = ALL) untuk tes ini saja.
 */
function makeDefinition(array $overrides = []): DocumentSequence
{
    return DocumentSequence::create(array_merge([
        'company_id' => DocumentSequence::DEFAULT_COMPANY_ID,
        'branch_id' => null,
        'document_type' => 'sales_order',
        'prefix' => 'SO',
        'format_pattern' => '{PREFIX}-{YYYY}-{SEQ}',
        'period_key' => DocumentSequence::PERIOD_ALL,
        'reset_policy' => 'yearly',
        'padding' => 4,
        'last_number' => 0,
        'is_active' => true,
    ], $overrides));
}

describe('Document Sequence API', function () {
    beforeEach(function () {
        actingAs(createTestUserWithPermissions([
            'document_sequence',
            'document_sequence.create',
            'document_sequence.edit',
            'document_sequence.delete',
        ]));
    });

    test('store creates a global definition with defaults', function () {
        $response = postJson('/api/document-sequences', [
            'document_type' => 'sales_quotation',
            'prefix' => 'SQ',
            'reset_policy' => 'yearly',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.format_pattern', '{PREFIX}-{YYYY}-{SEQ}')
            ->assertJsonPath('data.padding', 6)
            ->assertJsonPath('data.last_number', 0);

        assertDatabaseHas('document_sequences', [
            'document_type' => 'sales_quotation',
            'branch_id' => null,
            'period_key' => 'ALL',
        ]);
    });

    test('store rejects a duplicate global definition', function () {
        makeDefinition(['document_type' => 'credit_note', 'prefix' => 'CN']);

        postJson('/api/document-sequences', [
            'document_type' => 'credit_note',
            'prefix' => 'CN',
            'reset_policy' => 'yearly',
        ])->assertUnprocessable()->assertJsonValidationErrors('document_type');
    });

    test('store rejects an invalid reset policy', function () {
        postJson('/api/document-sequences', [
            'document_type' => 'ar_receipt',
            'prefix' => 'AR',
            'reset_policy' => 'weekly',
        ])->assertUnprocessable()->assertJsonValidationErrors('reset_policy');
    });

    test('index lists definitions and show returns one', function () {
        $sequence = makeDefinition(['document_type' => 'delivery_order', 'prefix' => 'DO']);

        getJson('/api/document-sequences')
            ->assertOk()
            ->assertJsonPath('data.0.document_type', 'delivery_order');

        getJson("/api/document-sequences/{$sequence->ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $sequence->ulid);
    });

    test('index filters by search term, is_active and per_page', function () {
        makeDefinition(['document_type' => 'purchase_invoice_filter', 'prefix' => 'PIF', 'is_active' => true]);
        makeDefinition(['document_type' => 'credit_note_filter', 'prefix' => 'CNF', 'is_active' => false]);

        getJson('/api/document-sequences?search=purchase_invoice_filter')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.document_type', 'purchase_invoice_filter');

        getJson('/api/document-sequences?is_active=0&search=credit_note_filter')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_active', false);

        getJson('/api/document-sequences?is_active=1&search=purchase_invoice_filter')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_active', true);

        getJson('/api/document-sequences?is_active=0&search=purchase_invoice_filter')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        getJson('/api/document-sequences?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1);
    });

    test('update changes padding and deactivates a definition', function () {
        $sequence = makeDefinition(['document_type' => 'sales_return', 'prefix' => 'SR']);

        putJson("/api/document-sequences/{$sequence->ulid}", [
            'padding' => 8,
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.padding', 8);

        assertDatabaseHas('document_sequences', ['id' => $sequence->id, 'padding' => 8, 'is_active' => false]);
    });

    test('destroy removes a definition', function () {
        $sequence = makeDefinition(['document_type' => 'customer_invoice', 'prefix' => 'INV']);

        deleteJson("/api/document-sequences/{$sequence->ulid}")->assertNoContent();

        assertDatabaseMissing('document_sequences', ['id' => $sequence->id]);
    });

    test('preview returns the next number without changing last_number', function () {
        $sequence = makeDefinition(['document_type' => 'purchase_quote', 'prefix' => 'PQ']);
        $counter = makeDefinition([
            'document_type' => 'purchase_quote',
            'prefix' => 'PQ',
            'period_key' => '2026',
            'last_number' => 7,
        ]);

        postJson('/api/document-sequences/preview', [
            'document_type' => 'purchase_quote',
            'date' => '2026-03-01',
        ])->assertOk()->assertJsonPath('number', 'PQ-2026-0008');

        assertDatabaseHas('document_sequences', ['id' => $counter->id, 'last_number' => 7]);
        assertDatabaseHas('document_sequences', ['id' => $sequence->id, 'last_number' => 0]);
    });

    test('a user without permission receives 403', function () {
        actingAs(createTestUserWithPermissions([]));

        getJson('/api/document-sequences')->assertForbidden();
        postJson('/api/document-sequences', [
            'document_type' => 'x',
            'prefix' => 'X',
            'reset_policy' => 'never',
        ])->assertForbidden();
    });

    test('create permission is required to store', function () {
        actingAs(createTestUserWithPermissions(['document_sequence']));

        postJson('/api/document-sequences', [
            'document_type' => 'x',
            'prefix' => 'X',
            'reset_policy' => 'never',
        ])->assertForbidden();
    });
});

describe('GenerateDocumentNumberAction', function () {
    test('yearly reset restarts the sequence each year', function () {
        makeDefinition(['prefix' => 'SO', 'reset_policy' => 'yearly']);
        $action = new GenerateDocumentNumberAction;

        expect($action->execute('sales_order', null, Carbon::parse('2026-12-31')))->toBe('SO-2026-0001')
            ->and($action->execute('sales_order', null, Carbon::parse('2026-12-31')))->toBe('SO-2026-0002')
            ->and($action->execute('sales_order', null, Carbon::parse('2027-01-01')))->toBe('SO-2027-0001');
    });

    test('monthly reset restarts the sequence each month', function () {
        makeDefinition(['prefix' => 'SO', 'reset_policy' => 'monthly', 'format_pattern' => '{PREFIX}-{YYYY}-{MM}-{SEQ}']);
        $action = new GenerateDocumentNumberAction;

        expect($action->execute('sales_order', null, Carbon::parse('2026-01-15')))->toBe('SO-2026-01-0001')
            ->and($action->execute('sales_order', null, Carbon::parse('2026-01-20')))->toBe('SO-2026-01-0002')
            ->and($action->execute('sales_order', null, Carbon::parse('2026-02-01')))->toBe('SO-2026-02-0001');
    });

    test('never reset keeps one running counter across periods', function () {
        makeDefinition(['prefix' => 'SO', 'reset_policy' => 'never', 'format_pattern' => '{PREFIX}-{SEQ}']);
        $action = new GenerateDocumentNumberAction;

        expect($action->execute('sales_order', null, Carbon::parse('2026-01-01')))->toBe('SO-0001')
            ->and($action->execute('sales_order', null, Carbon::parse('2027-06-01')))->toBe('SO-0002');
    });

    test('branch-specific definition takes precedence over the global one', function () {
        $branch = Branch::factory()->create();
        makeDefinition(['prefix' => 'GLB']);
        makeDefinition(['branch_id' => $branch->id, 'prefix' => 'BR', 'format_pattern' => '{PREFIX}-{BRANCH}-{SEQ}']);
        $action = new GenerateDocumentNumberAction;

        expect($action->execute('sales_order', $branch->id, Carbon::parse('2026-05-01')))
            ->toBe("BR-{$branch->id}-0001");
    });

    test('falls back to the global definition when the branch has none', function () {
        $branch = Branch::factory()->create();
        makeDefinition(['prefix' => 'GLB']);
        $action = new GenerateDocumentNumberAction;

        expect($action->execute('sales_order', $branch->id, Carbon::parse('2026-05-01')))
            ->toBe('GLB-2026-0001');
    });

    test('preview does not change last_number and matches the next execute', function () {
        makeDefinition(['prefix' => 'SO']);
        $counter = makeDefinition(['prefix' => 'SO', 'period_key' => '2026', 'last_number' => 41]);
        $action = new GenerateDocumentNumberAction;

        $preview = $action->preview('sales_order', null, Carbon::parse('2026-07-01'));

        expect($preview)->toBe('SO-2026-0042');
        expect($counter->fresh()->last_number)->toBe(41);
        expect($action->execute('sales_order', null, Carbon::parse('2026-07-01')))->toBe($preview);
    });

    test('sequential calls produce unique, gap-free numbers', function () {
        makeDefinition(['prefix' => 'SO', 'reset_policy' => 'never', 'format_pattern' => '{PREFIX}-{SEQ}']);
        $action = new GenerateDocumentNumberAction;

        $numbers = collect(range(1, 25))
            ->map(fn () => $action->execute('sales_order', null, Carbon::parse('2026-04-01')));

        expect($numbers->unique())->toHaveCount(25)
            ->and($numbers->first())->toBe('SO-0001')
            ->and($numbers->last())->toBe('SO-0025');
    });

    test('throws when no active definition exists', function () {
        (new GenerateDocumentNumberAction)->execute('unknown_document');
    })->throws(ModelNotFoundException::class);
});

describe('Integritas baris counter dan skop cabang (#959)', function () {
    test('database rejects a duplicate global definition even when branch_id is NULL', function () {
        makeDefinition(['document_type' => 'sales_invoice', 'prefix' => 'SI']);

        expect(fn () => makeDefinition(['document_type' => 'sales_invoice', 'prefix' => 'SI']))
            ->toThrow(QueryException::class, '_number_unique');
    });

    test('creating a new period counter inside an outer transaction keeps numbering correct', function () {
        makeDefinition(['prefix' => 'SO', 'reset_policy' => 'yearly']);
        $action = new GenerateDocumentNumberAction;

        $number = DB::transaction(fn () => $action->execute('sales_order', null, Carbon::parse('2026-08-01')));

        expect($number)->toBe('SO-2026-0001')
            ->and(DocumentSequence::query()->where('period_key', '2026')->value('last_number'))->toBe(1);
    });

    test('an explicit null company_id is treated as the default company and returns 422 on duplicate', function () {
        actingAs(createTestUserWithPermissions(['document_sequence', 'document_sequence.create']));
        makeDefinition(['document_type' => 'purchase_order', 'prefix' => 'PO']);

        postJson('/api/document-sequences', [
            'company_id' => null,
            'document_type' => 'purchase_order',
            'prefix' => 'PO',
            'reset_policy' => 'yearly',
        ])->assertUnprocessable()->assertJsonValidationErrors('document_type');
    });

    test('format_pattern without {SEQ} is rejected', function () {
        actingAs(createTestUserWithPermissions(['document_sequence', 'document_sequence.create']));

        postJson('/api/document-sequences', [
            'document_type' => 'goods_receipt',
            'prefix' => 'GR',
            'reset_policy' => 'yearly',
            'format_pattern' => '{PREFIX}-{YYYY}',
        ])->assertUnprocessable()->assertJsonValidationErrors('format_pattern');
    });

    test('{BRANCH} falls back to the requested branch when a global definition is used', function () {
        $branch = Branch::factory()->create();
        makeDefinition([
            'document_type' => 'stock_opname',
            'prefix' => 'SO',
            'format_pattern' => '{PREFIX}-{BRANCH}-{SEQ}',
            'reset_policy' => 'never',
        ]);

        expect((new GenerateDocumentNumberAction)->preview('stock_opname', $branch->id))
            ->toBe("SO-{$branch->id}-0001");
    });
});

/**
 * Daftar permission penuh untuk operator Document Sequence pada tes skop cabang.
 *
 * @return list<string>
 */
function documentSequencePermissions(): array
{
    return ['document_sequence', 'document_sequence.create', 'document_sequence.edit', 'document_sequence.delete'];
}

describe('Skop cabang Document Sequence (#959)', function () {
    test('branch-scoped user lists only own branch and never global definitions', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        makeDefinition(['document_type' => 'scope_global', 'prefix' => 'GB']);
        $own = makeDefinition(['document_type' => 'scope_own', 'prefix' => 'OW', 'branch_id' => $branchA->id]);
        makeDefinition(['document_type' => 'scope_other', 'prefix' => 'OT', 'branch_id' => $branchB->id]);

        Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, documentSequencePermissions()), ['*']);

        getJson('/api/document-sequences?branch_id=' . $branchB->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $own->ulid);
    });

    test('branch-scoped user cannot read, update or delete another branch or a global definition', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherBranch = makeDefinition(['document_type' => 'scope_b', 'prefix' => 'B', 'branch_id' => $branchB->id]);
        $global = makeDefinition(['document_type' => 'scope_g', 'prefix' => 'G']);

        Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, documentSequencePermissions()), ['*']);

        foreach ([$otherBranch, $global] as $sequence) {
            getJson("/api/document-sequences/{$sequence->ulid}")->assertNotFound();
            putJson("/api/document-sequences/{$sequence->ulid}", ['padding' => 9])->assertNotFound();
            deleteJson("/api/document-sequences/{$sequence->ulid}")->assertNotFound();
        }

        assertDatabaseHas('document_sequences', ['id' => $otherBranch->id, 'padding' => 4]);
        assertDatabaseHas('document_sequences', ['id' => $global->id]);
    });

    test('branch-scoped user cannot create a definition for another branch or a global one', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();

        Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, documentSequencePermissions()), ['*']);

        postJson('/api/document-sequences', [
            'branch_id' => $branchB->id,
            'document_type' => 'scope_create',
            'prefix' => 'SC',
            'reset_policy' => 'yearly',
        ])->assertForbidden();

        postJson('/api/document-sequences', [
            'document_type' => 'scope_create',
            'prefix' => 'SC',
            'reset_policy' => 'yearly',
        ])->assertForbidden();

        assertDatabaseMissing('document_sequences', ['document_type' => 'scope_create']);
    });

    test('branch-scoped user can create a definition for own branch', function () {
        $branchA = Branch::factory()->create();

        Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, documentSequencePermissions()), ['*']);

        postJson('/api/document-sequences', [
            'branch_id' => $branchA->id,
            'document_type' => 'scope_own_create',
            'prefix' => 'OC',
            'reset_policy' => 'yearly',
        ])->assertCreated();
    });

    test('branch-scoped user can create for own branch when branch_id is a numeric string', function () {
        $branchA = Branch::factory()->create();

        Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, documentSequencePermissions()), ['*']);

        postJson('/api/document-sequences', [
            'branch_id' => (string) $branchA->id,
            'document_type' => 'scope_string_branch',
            'prefix' => 'SB',
            'reset_policy' => 'yearly',
        ])->assertCreated();
    });

    test('branch-scoped user gets 403 not 422 when the type exists in another branch or globally', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        makeDefinition(['document_type' => 'scope_dup_other', 'prefix' => 'DO', 'branch_id' => $branchB->id]);
        makeDefinition(['document_type' => 'scope_dup_global', 'prefix' => 'DG']);

        Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, documentSequencePermissions()), ['*']);

        postJson('/api/document-sequences', [
            'branch_id' => $branchB->id,
            'document_type' => 'scope_dup_other',
            'prefix' => 'DO',
            'reset_policy' => 'yearly',
        ])->assertForbidden();

        postJson('/api/document-sequences', [
            'document_type' => 'scope_dup_global',
            'prefix' => 'DG',
            'reset_policy' => 'yearly',
        ])->assertForbidden();
    });

    test('branch-scoped user preview cannot probe another branch definition', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        makeDefinition(['document_type' => 'scope_preview', 'prefix' => 'GL']);
        makeDefinition([
            'document_type' => 'scope_preview',
            'prefix' => 'BB',
            'branch_id' => $branchB->id,
            'format_pattern' => '{PREFIX}-{SEQ}',
            'reset_policy' => 'never',
        ]);

        Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, documentSequencePermissions()), ['*']);

        // Pratinjau untuk cabang B jatuh ke definisi global (cabang A tidak boleh melihat definisi cabang B).
        postJson('/api/document-sequences/preview', [
            'document_type' => 'scope_preview',
            'branch_id' => $branchB->id,
            'date' => '2026-01-01',
        ])->assertOk()->assertJsonPath('number', 'GL-2026-0001');
    });

    test('user without edit permission receives 403 on update', function () {
        $sequence = makeDefinition(['document_type' => 'perm_edit', 'prefix' => 'PE']);
        Sanctum::actingAs(createTestUserWithPermissions(['document_sequence']), ['*']);

        putJson("/api/document-sequences/{$sequence->ulid}", ['padding' => 8])->assertForbidden();
    });

    test('user without delete permission receives 403 on destroy', function () {
        $sequence = makeDefinition(['document_type' => 'perm_delete', 'prefix' => 'PD']);
        Sanctum::actingAs(createTestUserWithPermissions(['document_sequence']), ['*']);

        deleteJson("/api/document-sequences/{$sequence->ulid}")->assertForbidden();
        assertDatabaseHas('document_sequences', ['id' => $sequence->id]);
    });

    test('period counter rows cannot be shown, updated or deleted via the API', function () {
        $counter = makeDefinition(['document_type' => 'counter_row', 'prefix' => 'CR', 'period_key' => '2026', 'last_number' => 3]);
        actingAs(createTestUserWithPermissions(documentSequencePermissions()));

        getJson("/api/document-sequences/{$counter->ulid}")->assertNotFound();
        putJson("/api/document-sequences/{$counter->ulid}", ['padding' => 9])->assertNotFound();
        deleteJson("/api/document-sequences/{$counter->ulid}")->assertNotFound();

        assertDatabaseHas('document_sequences', ['id' => $counter->id, 'last_number' => 3, 'padding' => 4]);
    });
});

<?php

use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Models\Branch;
use App\Models\DocumentSequence;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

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

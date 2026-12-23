<?php

namespace Tests\Feature\AssetMovements;

use App\Models\Asset;
use App\Models\AssetLocation;
use App\Models\AssetMovement;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('asset-movements');

beforeEach(function () {
    $this->user = createTestUserWithPermissions([
        'asset_movement',
        'asset_movement.create',
        'asset_movement.edit',
        'asset_movement.delete',
    ]);
    actingAs($this->user);
});

test('it returns asset movement index', function () {
    AssetMovement::factory()->count(3)->create();

    $response = getJson('/api/asset-movements');

    $response->assertStatus(200)
        ->assertJsonStructure(['data', 'meta', 'links']);
});

test('it stores new asset movement', function () {
    $asset = Asset::factory()->create();
    $toBranch = Branch::factory()->create();
    $toLocation = AssetLocation::factory()->create(['branch_id' => $toBranch->id]);

    $data = [
        'asset_id' => $asset->id,
        'movement_type' => 'transfer',
        'moved_at' => now()->format('Y-m-d H:i:s'),
        'to_branch_id' => $toBranch->id,
        'to_location_id' => $toLocation->id,
        'reference' => 'MOV-001',
        'notes' => 'Test transfer',
    ];

    $response = postJson('/api/asset-movements', $data);

    $response->assertStatus(201);
    assertDatabaseHas('asset_movements', ['reference' => 'MOV-001']);
});

test('it shows asset movement', function () {
    $movement = AssetMovement::factory()->create();

    $response = getJson("/api/asset-movements/{$movement->id}");

    $response->assertStatus(200)
        ->assertJsonPath('data.id', $movement->id);
});

test('it updates existing asset movement', function () {
    $movement = AssetMovement::factory()->create();

    $response = putJson("/api/asset-movements/{$movement->id}", [
        'moved_at' => now()->format('Y-m-d H:i:s'),
        'notes' => 'Updated notes',
    ]);

    $response->assertStatus(200);
    assertDatabaseHas('asset_movements', [
        'id' => $movement->id,
        'notes' => 'Updated notes',
    ]);
});

test('it deletes asset movement', function () {
    $movement = AssetMovement::factory()->create();

    $response = deleteJson("/api/asset-movements/{$movement->id}");

    $response->assertStatus(200);
    $this->assertDatabaseMissing('asset_movements', ['id' => $movement->id]);
});

test('it keeps the movement history of a deleted asset and rejects deleting it (#1936)', function () {
    $asset = Asset::factory()->create(['asset_code' => 'FA-2026-0301']);
    $movement = AssetMovement::factory()->create(['asset_id' => $asset->id, 'movement_type' => 'transfer']);
    $asset->delete();
    $before = Asset::withTrashed()->findOrFail($asset->id)->getAttributes();

    deleteJson("/api/asset-movements/{$movement->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'asset_movements.asset_deleted')
        ->assertJsonPath('message', __('asset_movements.asset_deleted'));

    assertDatabaseHas('asset_movements', ['id' => $movement->id]);
    expect(Asset::withTrashed()->findOrFail($asset->id)->getAttributes())->toBe($before);

    getJson('/api/asset-movements')
        ->assertOk()
        ->assertJsonPath('data.0.id', $movement->id)
        ->assertJsonPath('data.0.asset.asset_code', 'FA-2026-0301');
});

test('it stores a supporting document with the movement', function () {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('uploads.disk', 'local');

    $asset = Asset::factory()->create();
    $upload = completedChunkedUpload($this->user, 'asset_movement_document', 'movement-proof.pdf', 'application/pdf', '%PDF-1.4 proof');

    $response = postJson('/api/asset-movements', [
        'asset_id' => $asset->id,
        'movement_type' => 'adjustment',
        'moved_at' => now()->format('Y-m-d H:i:s'),
        'document_upload_id' => $upload->id,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.document_name', 'movement-proof.pdf');

    $path = AssetMovement::latest('id')->value('document_path');
    expect($path)->toStartWith('asset-movements/documents/');
    Storage::disk('public')->assertExists($path);
    expect($upload->refresh()->used_at)->not->toBeNull();
});

test('it rejects a document token that belongs to another user', function () {
    Storage::fake('local');
    config()->set('uploads.disk', 'local');

    $asset = Asset::factory()->create();
    $foreign = completedChunkedUpload(User::factory()->create(), 'asset_movement_document', 'proof.pdf', 'application/pdf');

    postJson('/api/asset-movements', [
        'asset_id' => $asset->id,
        'movement_type' => 'adjustment',
        'moved_at' => now()->format('Y-m-d H:i:s'),
        'document_upload_id' => $foreign->id,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['document_upload_id']);

    expect(AssetMovement::count())->toBe(0);
});

test('it rejects a document token issued for a different purpose', function () {
    Storage::fake('local');
    config()->set('uploads.disk', 'local');

    $asset = Asset::factory()->create();
    $wrong = completedChunkedUpload($this->user, 'vehicle_loan_selfie', 'selfie.jpg');

    postJson('/api/asset-movements', [
        'asset_id' => $asset->id,
        'movement_type' => 'adjustment',
        'moved_at' => now()->format('Y-m-d H:i:s'),
        'document_upload_id' => $wrong->id,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['document_upload_id']);
});

test('it rejects a document token that is not a completed upload', function () {
    Storage::fake('local');
    config()->set('uploads.disk', 'local');

    $asset = Asset::factory()->create();
    $upload = completedChunkedUpload($this->user, 'asset_movement_document', 'proof.pdf', 'application/pdf');
    $upload->update(['status' => ChunkedUpload::STATUS_USED, 'used_at' => now()]);

    postJson('/api/asset-movements', [
        'asset_id' => $asset->id,
        'movement_type' => 'adjustment',
        'moved_at' => now()->format('Y-m-d H:i:s'),
        'document_upload_id' => $upload->id,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['document_upload_id']);
});

test('it replaces an existing document on update', function () {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('uploads.disk', 'local');

    $movement = AssetMovement::factory()->create([
        'document_path' => 'asset-movements/documents/old.pdf',
        'document_name' => 'old.pdf',
    ]);
    Storage::disk('public')->put('asset-movements/documents/old.pdf', 'old');
    $upload = completedChunkedUpload($this->user, 'asset_movement_document', 'replacement.pdf', 'application/pdf', '%PDF-1.4 new');

    $response = putJson("/api/asset-movements/{$movement->id}", [
        'moved_at' => now()->format('Y-m-d H:i:s'),
        'document_upload_id' => $upload->id,
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.document_name', 'replacement.pdf');

    expect($response->json('data.document_url'))
        ->toContain('/storage/asset-movements/documents/');

    Storage::disk('public')->assertMissing('asset-movements/documents/old.pdf');
    expect($movement->fresh()->document_path)->toContain('asset-movements/documents/');
});

test('it keeps the old document and the token when the update fails to save', function () {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('uploads.disk', 'local');

    $movement = AssetMovement::factory()->create([
        'document_path' => 'asset-movements/documents/old.pdf',
        'document_name' => 'old.pdf',
    ]);
    Storage::disk('public')->put('asset-movements/documents/old.pdf', 'old');
    $upload = completedChunkedUpload($this->user, 'asset_movement_document', 'replacement.pdf', 'application/pdf');

    AssetMovement::updating(function () {
        throw new RuntimeException('database unavailable');
    });

    $this->withoutExceptionHandling();

    try {
        expect(fn () => putJson("/api/asset-movements/{$movement->id}", [
            'moved_at' => now()->format('Y-m-d H:i:s'),
            'document_upload_id' => $upload->id,
        ]))->toThrow(RuntimeException::class, 'database unavailable');
    } finally {
        AssetMovement::getEventDispatcher()->forget('eloquent.updating: ' . AssetMovement::class);
    }

    Storage::disk('public')->assertExists('asset-movements/documents/old.pdf');
    expect($movement->fresh()->document_path)->toBe('asset-movements/documents/old.pdf');
    expect(Storage::disk('public')->allFiles('asset-movements/documents'))->toHaveCount(1);
    expect($upload->refresh()->used_at)->toBeNull();
});

test('it keeps the document token reusable and leaves no permanent file when the store fails to save', function () {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('uploads.disk', 'local');

    $asset = Asset::factory()->create();
    $upload = completedChunkedUpload($this->user, 'asset_movement_document', 'movement-proof.pdf', 'application/pdf');

    AssetMovement::creating(function () {
        throw new RuntimeException('database unavailable');
    });

    $this->withoutExceptionHandling();

    try {
        expect(fn () => postJson('/api/asset-movements', [
            'asset_id' => $asset->id,
            'movement_type' => 'adjustment',
            'moved_at' => now()->format('Y-m-d H:i:s'),
            'document_upload_id' => $upload->id,
        ]))->toThrow(RuntimeException::class, 'database unavailable');
    } finally {
        AssetMovement::getEventDispatcher()->forget('eloquent.creating: ' . AssetMovement::class);
    }

    expect(Storage::disk('public')->allFiles('asset-movements/documents'))->toBeEmpty();
    expect(Storage::disk('local')->exists('tmp/uploads/' . $upload->id))->toBeTrue();
    expect($upload->refresh()->used_at)->toBeNull();
    expect(AssetMovement::count())->toBe(0);
});

test('it still serves a legacy document that was stored before chunked uploads', function () {
    Storage::fake('public');

    $movement = AssetMovement::factory()->create([
        'document_path' => 'asset-movements/documents/legacy.pdf',
        'document_name' => 'legacy.pdf',
    ]);
    Storage::disk('public')->put('asset-movements/documents/legacy.pdf', '%PDF-1.4 legacy');

    getJson("/api/asset-movements/{$movement->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.document_name', 'legacy.pdf')
        ->assertJsonPath('data.document_url', fn ($url) => str_contains((string) $url, 'asset-movements/documents/legacy.pdf'));

    Storage::disk('public')->assertExists('asset-movements/documents/legacy.pdf');
});

test('it exposes a null document url when no document is attached', function () {
    $movement = AssetMovement::factory()->create();

    getJson("/api/asset-movements/{$movement->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.document_url', null);
});

<?php

use App\Actions\Manufacturing\SaveBomAction;
use App\Exceptions\ApiErrorException;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Manufacturing\BomCycleDetector;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('manufacturing');

const VERSIONED_BOM_MIGRATION = '2026_12_30_000043_create_versioned_bom_tables';

function versionedBomActor(array $extra = []): User
{
    $user = createTestUserWithPermissions(['bom', 'bom.create', 'bom.edit', 'bom.delete', ...$extra]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Tanpa `$branch`, produk milik perusahaan default; BOM perusahaan lain wajib memakai produk dari cabangnya sendiri.
 */
function versionedBomProduct(string $type = 'finished_good', string $cost = '0.00', ?Branch $branch = null): Product
{
    return Product::factory()->create([
        'type' => $type,
        'cost' => $cost,
        ...($branch !== null ? ['branch_id' => $branch->id] : []),
    ]);
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function versionedBomPayload(Product $finished, array $lines, array $extra = []): array
{
    return [
        'finished_product_id' => $finished->id,
        'code' => 'BOM-' . $finished->code,
        'name' => 'BOM ' . $finished->name,
        'lines' => $lines,
        ...$extra,
    ];
}

function versionedBomCreate(Product $finished, array $lines, array $extra = [], bool $activate = true): string
{
    $response = postJson('/api/boms', versionedBomPayload($finished, $lines, $extra))->assertCreated();
    $ulid = (string) $response->json('data.ulid');

    if ($activate) {
        postJson("/api/boms/{$ulid}/versions/{$response->json('data.versions.0.ulid')}/activate")->assertOk();
    }

    return $ulid;
}

function versionedBomMigration(): object
{
    return require database_path('migrations/' . VERSIONED_BOM_MIGRATION . '.php');
}

describe('CRUD via ULID', function () {
    test('POST membuat header + versi 1 draft + baris, 201 dengan default non-null', function () {
        versionedBomActor();
        $finished = versionedBomProduct();
        $material = versionedBomProduct('raw_material');

        $response = postJson('/api/boms', versionedBomPayload($finished, [
            ['raw_material_id' => $material->id, 'quantity' => '2.5', 'waste_percentage' => '4'],
        ], ['description' => 'Resep utama']))->assertCreated();

        $response->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.versions.0.status', 'draft')
            ->assertJsonPath('data.versions.0.version_number', 1)
            ->assertJsonPath('data.versions.0.standard_batch_size', '1.0000')
            ->assertJsonPath('data.versions.0.lines.0.quantity', '2.5000')
            ->assertJsonPath('data.versions.0.lines.0.waste_percentage', '4.00')
            ->assertJsonPath('data.versions.0.lines.0.unit_id', $material->unit_id)
            ->assertJsonPath('data.versions_count', 1);

        expect($response->json('data.ulid'))->toHaveLength(26)
            ->and($response->json('data.company_id'))->not->toBeNull()
            ->and($response->json('data.created_at'))->not->toBeNull();

        $this->assertDatabaseHas('bill_of_materials', [
            'finished_product_id' => $finished->id,
            'raw_material_id' => $material->id,
            'bom_version_id' => $response->json('data.versions.0.id'),
        ]);
    });

    test('GET index (paginasi, search, filter) dan show memakai ULID', function () {
        versionedBomActor();
        $first = versionedBomProduct();
        $second = versionedBomProduct();
        $material = versionedBomProduct('raw_material');
        $firstUlid = versionedBomCreate($first, [['raw_material_id' => $material->id, 'quantity' => '1']], ['code' => 'BOM-ALPHA', 'name' => 'Rangka Alpha']);
        versionedBomCreate($second, [['raw_material_id' => $material->id, 'quantity' => '1']], ['code' => 'BOM-BETA', 'name' => 'Rangka Beta', 'is_active' => false]);

        getJson('/api/boms?per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2);
        getJson('/api/boms?search=ALPHA')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $firstUlid);
        getJson('/api/boms?search=' . urlencode('%'))->assertOk()->assertJsonCount(0, 'data');
        getJson("/api/boms?finished_product_id={$second->id}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'BOM-BETA');
        getJson('/api/boms?is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'BOM-BETA');
        getJson("/api/boms/{$firstUlid}")->assertOk()->assertJsonPath('data.code', 'BOM-ALPHA')->assertJsonPath('data.active_version_number', 1);
        getJson('/api/boms?is_active[]=1')->assertStatus(422);
    });

    test('PUT memperbarui header dan versi draft beserta baris', function () {
        versionedBomActor();
        $finished = versionedBomProduct();
        $old = versionedBomProduct('raw_material');
        $new = versionedBomProduct('raw_material');
        $ulid = versionedBomCreate($finished, [['raw_material_id' => $old->id, 'quantity' => '1']], activate: false);

        putJson("/api/boms/{$ulid}", [
            'name' => 'Nama Baru',
            'standard_batch_size' => '2',
            'effective_from' => '2027-01-01',
            'effective_to' => '2027-12-31',
            'lines' => [['raw_material_id' => $new->id, 'quantity' => '3', 'waste_percentage' => '2.5']],
        ])->assertOk()
            ->assertJsonPath('data.name', 'Nama Baru')
            ->assertJsonPath('data.versions.0.standard_batch_size', '2.0000')
            ->assertJsonPath('data.versions.0.effective_from', '2027-01-01')
            ->assertJsonCount(1, 'data.versions.0.lines')
            ->assertJsonPath('data.versions.0.lines.0.raw_material_id', $new->id);

        $this->assertDatabaseMissing('bill_of_materials', ['raw_material_id' => $old->id]);

        putJson("/api/boms/{$ulid}", ['effective_from' => '2027-06-01', 'effective_to' => '2027-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('effective_to');
    });

    test('PUT menolak mengubah versi aktif dan DELETE bersih untuk BOM draft', function () {
        versionedBomActor();
        $finished = versionedBomProduct();
        $material = versionedBomProduct('raw_material');
        $ulid = versionedBomCreate($finished, [['raw_material_id' => $material->id, 'quantity' => '1']]);
        $activeVersion = (string) getJson("/api/boms/{$ulid}")->json('data.versions.0.ulid');

        putJson("/api/boms/{$ulid}", ['version_ulid' => $activeVersion, 'notes' => 'ubah'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_version_locked');
        deleteJson("/api/boms/{$ulid}")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_active_locked');

        $other = versionedBomProduct();
        $draftUlid = versionedBomCreate($other, [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        deleteJson("/api/boms/{$draftUlid}")->assertNoContent();

        $this->assertDatabaseMissing('bom_headers', ['ulid' => $draftUlid]);
        expect(BillOfMaterial::query()->where('finished_product_id', $other->id)->count())->toBe(0);
    });

    test('DELETE ditolak 422 bila produk jadi dipakai perintah produksi', function () {
        versionedBomActor();
        $finished = versionedBomProduct();
        $material = versionedBomProduct('raw_material');
        $ulid = versionedBomCreate($finished, [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        ProductionOrder::factory()->create(['product_id' => $finished->id, 'branch_id' => Branch::factory()->create()->id, 'status' => 'draft']);

        deleteJson("/api/boms/{$ulid}")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_in_use');
        $this->assertDatabaseHas('bom_headers', ['ulid' => $ulid]);
    });

    test('tanpa izin menghasilkan 403 dan ULID tak dikenal 404', function () {
        $material = versionedBomProduct('raw_material');
        $finished = versionedBomProduct();

        $existing = BomHeader::factory()->create();

        Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
        getJson('/api/boms')->assertForbidden();

        Sanctum::actingAs(createTestUserWithPermissions(['bom']), ['*']);
        getJson('/api/boms')->assertOk();
        postJson('/api/boms', versionedBomPayload($finished, [['raw_material_id' => $material->id, 'quantity' => '1']]))->assertForbidden();
        putJson("/api/boms/{$existing->ulid}", ['name' => 'x'])->assertForbidden();
        deleteJson("/api/boms/{$existing->ulid}")->assertForbidden();

        versionedBomActor();
        getJson('/api/boms/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    });

    test('validasi ketat: notasi ilmiah, array, duplikat, jasa, dan produk ganda tanpa HTTP 500', function () {
        versionedBomActor();
        $finished = versionedBomProduct();
        $material = versionedBomProduct('raw_material');
        $service = versionedBomProduct('service');
        $line = ['raw_material_id' => $material->id, 'quantity' => '1'];

        postJson('/api/boms', versionedBomPayload($finished, [[...$line, 'quantity' => '1e5']]))->assertStatus(422)->assertJsonValidationErrors('lines.0.quantity');
        postJson('/api/boms', versionedBomPayload($finished, [[...$line, 'quantity' => '0']]))->assertStatus(422);
        postJson('/api/boms', versionedBomPayload($finished, [[...$line, 'waste_percentage' => '100.01']]))->assertStatus(422);
        postJson('/api/boms', versionedBomPayload($finished, [$line], ['standard_batch_size' => '1e2']))->assertStatus(422)->assertJsonValidationErrors('standard_batch_size');
        postJson('/api/boms', versionedBomPayload($finished, [$line], ['effective_from' => '01-02-2027']))->assertStatus(422)->assertJsonValidationErrors('effective_from');
        postJson('/api/boms', versionedBomPayload($finished, [$line, $line]))->assertStatus(422);
        postJson('/api/boms', versionedBomPayload($finished, [['raw_material_id' => $service->id, 'quantity' => '1']]))->assertStatus(422);
        postJson('/api/boms', [...versionedBomPayload($finished, [$line]), 'finished_product_id' => [1, 2]])->assertStatus(422);
        postJson('/api/boms', [...versionedBomPayload($finished, [$line]), 'lines' => [['raw_material_id' => [[1]], 'quantity' => ['x']]]])->assertStatus(422);
        postJson('/api/boms', [...versionedBomPayload($finished, [$line]), 'lines' => 'bukan-array'])->assertStatus(422);
        postJson('/api/boms', versionedBomPayload($material, [$line]))->assertStatus(422)->assertJsonValidationErrors('finished_product_id');

        versionedBomCreate($finished, [$line], activate: false);
        postJson('/api/boms', versionedBomPayload($finished, [$line], ['code' => 'BOM-LAIN']))->assertStatus(422)->assertJsonValidationErrors('finished_product_id');
    });

    test('BOM cabang lain tidak terbaca (404) dan tidak bisa diubah lintas cabang', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $material = versionedBomProduct('raw_material');
        $foreign = BomHeader::factory()->create(['branch_id' => $branchB->id, 'company_id' => $branchB->company_id]);
        $shared = BomHeader::factory()->create(['branch_id' => null]);

        $user = createTestUserWithPermissions(['bom', 'bom.create', 'bom.edit', 'bom.delete']);
        Employment::factory()->create([
            'employee_id' => $user->employee->id,
            'company_id' => $branchA->company_id,
            'branch_id' => $branchA->id,
            'is_current' => true,
        ]);
        Sanctum::actingAs($user, ['*']);

        getJson("/api/boms/{$foreign->ulid}")->assertNotFound();
        getJson("/api/boms/{$shared->ulid}")->assertOk();
        putJson("/api/boms/{$foreign->ulid}", ['name' => 'x'])->assertNotFound();
        deleteJson("/api/boms/{$foreign->ulid}")->assertNotFound();
        putJson("/api/boms/{$shared->ulid}", ['name' => 'x'])->assertNotFound();
        postJson('/api/boms', versionedBomPayload(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], ['branch_id' => $branchB->id]))->assertForbidden();

        $ids = collect(getJson('/api/boms')->assertOk()->json('data'))->pluck('ulid')->all();
        expect($ids)->toContain($shared->ulid)->not->toContain($foreign->ulid);
    });
});

describe('Ledakan multi-level & costing', function () {
    test('3 tingkat dengan waste BCMath dan moving-average cost (fallback ke products.cost)', function () {
        versionedBomActor();
        $warehouse = Warehouse::factory()->create();
        $finished = versionedBomProduct('finished_good');
        $sub = versionedBomProduct('work_in_progress');
        $rawA = versionedBomProduct('raw_material', '999.00');
        $rawB = versionedBomProduct('raw_material', '200.00');

        StockMovement::factory()->create([
            'product_id' => $rawA->id, 'warehouse_id' => $warehouse->id, 'movement_type' => 'goods_receipt',
            'average_cost_after' => '1000.00', 'moved_at' => now()->subDays(3),
        ]);
        StockMovement::factory()->create([
            'product_id' => $rawA->id, 'warehouse_id' => $warehouse->id, 'movement_type' => 'goods_receipt',
            'average_cost_after' => '1500.50', 'moved_at' => now()->subDay(),
        ]);

        // Sub-assembly: 1 unit = 3 rawA + 5% waste. FG: 2 sub + 10% waste, plus 1 rawB tanpa waste.
        versionedBomCreate($sub, [['raw_material_id' => $rawA->id, 'quantity' => '3', 'waste_percentage' => '5']]);
        $ulid = versionedBomCreate($finished, [
            ['raw_material_id' => $sub->id, 'quantity' => '2', 'waste_percentage' => '10', 'sequence' => 0],
            ['raw_material_id' => $rawB->id, 'quantity' => '1', 'waste_percentage' => '0', 'sequence' => 1],
        ]);

        $data = getJson("/api/boms/{$ulid}/explode?quantity=10&warehouse_id={$warehouse->id}")->assertOk()->json('data');

        // sub = 2 * 1.10 * 10 = 22 ; rawA = 22 * 3 * 1.05 = 69.3 ; biaya rawA = 69.3 * 1500.50 = 103984.65
        expect($data['quantity'])->toBe('10.0000')
            ->and($data['tree'][0]['is_sub_assembly'])->toBeTrue()
            ->and($data['tree'][0]['required_quantity'])->toBe('22.0000')
            ->and($data['tree'][0]['children'][0]['level'])->toBe(2)
            ->and($data['tree'][0]['children'][0]['required_quantity'])->toBe('69.3000')
            ->and($data['tree'][0]['children'][0]['unit_cost'])->toBe('1500.50')
            ->and($data['tree'][0]['children'][0]['material_cost'])->toBe('103984.65')
            ->and($data['tree'][0]['material_cost'])->toBe('103984.65')
            ->and($data['tree'][1]['required_quantity'])->toBe('10.0000')
            ->and($data['tree'][1]['unit_cost'])->toBe('200.00')
            ->and($data['raw_materials'])->toHaveCount(2)
            ->and($data['total_material_cost'])->toBe('105984.65');

        $byCode = collect($data['raw_materials'])->keyBy('product_id');
        expect($byCode[$rawA->id]['required_quantity'])->toBe('69.3000')
            ->and($byCode[$rawB->id]['material_cost'])->toBe('2000.00');

        // Tanpa gudang: tetap memakai pergerakan stok terbaru lintas gudang.
        $anyWarehouse = getJson("/api/boms/{$ulid}/explode?quantity=10")->assertOk()->json('data');
        expect($anyWarehouse['total_material_cost'])->toBe('105984.65');
    });

    test('hasil per resep (yield) membagi kebutuhan dan agregat menjumlahkan bahan yang sama', function () {
        versionedBomActor();
        $finished = versionedBomProduct();
        $sub = versionedBomProduct('work_in_progress');
        $shared = versionedBomProduct('raw_material', '100.00');

        versionedBomCreate($sub, [['raw_material_id' => $shared->id, 'quantity' => '1']]);
        $ulid = versionedBomCreate($finished, [
            ['raw_material_id' => $sub->id, 'quantity' => '1'],
            ['raw_material_id' => $shared->id, 'quantity' => '3', 'waste_percentage' => '0'],
        ], ['standard_batch_size' => '4']);

        // Q=8, yield=4 -> faktor 2: sub 2, shared langsung 6, shared via sub 2 => agregat 8 x 100.00.
        $data = getJson("/api/boms/{$ulid}/explode?quantity=8")->assertOk()->json('data');

        expect($data['raw_materials'])->toHaveCount(1)
            ->and($data['raw_materials'][0]['required_quantity'])->toBe('8.0000')
            ->and($data['total_material_cost'])->toBe('800.00');
    });

    test('explode memilih versi lewat version_ulid, menolak tanpa versi aktif dan input tidak valid', function () {
        versionedBomActor();
        $finished = versionedBomProduct();
        $material = versionedBomProduct('raw_material', '10.00');
        $ulid = versionedBomCreate($finished, [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        $draftUlid = (string) getJson("/api/boms/{$ulid}")->json('data.versions.0.ulid');

        getJson("/api/boms/{$ulid}/explode")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_no_active_version');
        getJson("/api/boms/{$ulid}/explode?version_ulid={$draftUlid}&quantity=3")->assertOk()->assertJsonPath('data.total_material_cost', '30.00');
        getJson("/api/boms/{$ulid}/explode?version_ulid=01HZZZZZZZZZZZZZZZZZZZZZZZ")->assertNotFound();
        getJson("/api/boms/{$ulid}/explode?version_ulid={$draftUlid}&quantity=1e3")->assertStatus(422);
        getJson("/api/boms/{$ulid}/explode?version_ulid={$draftUlid}&quantity=0")->assertStatus(422);
        getJson("/api/boms/{$ulid}/explode?version_ulid={$draftUlid}&warehouse_id[]=1")->assertStatus(422);
    });
});

describe('BomCycleDetector', function () {
    test('menolak referensi diri A -> A dengan 422', function () {
        versionedBomActor();
        $a = versionedBomProduct();
        $material = versionedBomProduct('raw_material');

        postJson('/api/boms', versionedBomPayload($a, [['raw_material_id' => $a->id, 'quantity' => '1']]))
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_cycle_detected');
        $this->assertDatabaseMissing('bom_headers', ['finished_product_id' => $a->id]);

        // Siklus lewat PUT: A -> material valid, lalu diubah menjadi A -> A.
        $ulid = versionedBomCreate($a, [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        putJson("/api/boms/{$ulid}", ['lines' => [['raw_material_id' => $a->id, 'quantity' => '1']]])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_cycle_detected');
    });

    test('menolak siklus tidak langsung A -> B -> C -> A', function () {
        versionedBomActor();
        $a = versionedBomProduct('work_in_progress');
        $b = versionedBomProduct('work_in_progress');
        $c = versionedBomProduct('work_in_progress');

        versionedBomCreate($b, [['raw_material_id' => $c->id, 'quantity' => '1']], activate: false);
        versionedBomCreate($a, [['raw_material_id' => $b->id, 'quantity' => '1']], activate: false);

        postJson('/api/boms', versionedBomPayload($c, [['raw_material_id' => $a->id, 'quantity' => '1']]))
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_cycle_detected');
        $this->assertDatabaseMissing('bom_headers', ['finished_product_id' => $c->id]);
    });

    test('menolak kedalaman lebih dari 10 tingkat dan menerima tepat 10', function () {
        versionedBomActor();
        $chain = collect(range(0, 11))->map(fn (): Product => versionedBomProduct('work_in_progress'))->all();

        // P10 -> P11 ... P1 -> P2 : 10 sisi dari P1 hingga P11 (tepat batas).
        for ($index = 10; $index >= 1; $index--) {
            versionedBomCreate($chain[$index], [['raw_material_id' => $chain[$index + 1]->id, 'quantity' => '1']], activate: false);
        }

        postJson('/api/boms', versionedBomPayload($chain[0], [['raw_material_id' => $chain[1]->id, 'quantity' => '1']]))
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_depth_exceeded');
        $this->assertDatabaseMissing('bom_headers', ['finished_product_id' => $chain[0]->id]);
    });

    test('assertValid melempar ApiErrorException dan mengabaikan versi arsip', function () {
        $a = versionedBomProduct();
        $b = versionedBomProduct();
        $header = BomHeader::factory()->create(['finished_product_id' => $b->id]);
        $archived = BomVersion::factory()->create(['bom_header_id' => $header->id, 'status' => BomVersion::STATUS_ARCHIVED]);
        BillOfMaterial::factory()->create(['bom_version_id' => $archived->id, 'finished_product_id' => $b->id, 'raw_material_id' => $a->id]);

        $detector = app(BomCycleDetector::class);

        // Sisi arsip B -> A diabaikan, sehingga A -> B valid.
        $detector->assertValid($a->id, [$b->id]);
        expect(true)->toBeTrue();

        $archived->update(['status' => BomVersion::STATUS_DRAFT]);

        expect(fn () => $detector->assertValid($a->id, [$b->id]))
            ->toThrow(ApiErrorException::class);
        // Header yang sedang disimpan dikecualikan: sisinya diganti kandidat.
        $detector->assertValid($a->id, [$b->id], $header->id);
    });
});

describe('Aktivasi & klon versi', function () {
    test('aktivasi mengarsipkan versi aktif sebelumnya secara atomik, klon membuat draft berikutnya', function () {
        versionedBomActor();
        $finished = versionedBomProduct();
        $material = versionedBomProduct('raw_material');
        $ulid = versionedBomCreate($finished, [['raw_material_id' => $material->id, 'quantity' => '2', 'waste_percentage' => '3']], ['notes' => 'Resep awal']);
        $v1 = (string) getJson("/api/boms/{$ulid}")->json('data.versions.0.ulid');

        $cloned = postJson("/api/boms/{$ulid}/versions/{$v1}/clone")->assertCreated();
        $v2 = (string) $cloned->json('data.versions.1.ulid');

        expect($cloned->json('data.versions.1.version_number'))->toBe(2)
            ->and($cloned->json('data.versions.1.status'))->toBe('draft')
            ->and($cloned->json('data.versions.1.notes'))->toBe('Resep awal')
            ->and($cloned->json('data.versions.1.lines.0.quantity'))->toBe('2.0000')
            ->and($cloned->json('data.versions.1.lines.0.waste_percentage'))->toBe('3.00')
            ->and($cloned->json('data.versions.0.status'))->toBe('active');

        postJson("/api/boms/{$ulid}/versions/{$v2}/activate")->assertOk()
            ->assertJsonPath('data.active_version_number', 2)
            ->assertJsonPath('data.versions.0.status', 'archived')
            ->assertJsonPath('data.versions.1.status', 'active');

        // Idempoten: mengaktifkan versi yang sudah aktif tetap satu versi aktif.
        postJson("/api/boms/{$ulid}/versions/{$v2}/activate")->assertOk();
        $header = BomHeader::query()->where('ulid', $ulid)->firstOrFail();
        expect(BomVersion::query()->where('bom_header_id', $header->id)->where('status', 'active')->count())->toBe(1);

        // Klon dari versi arsip menomori 3, dan versi tanpa komponen tidak dapat diaktifkan.
        postJson("/api/boms/{$ulid}/versions/{$v1}/clone")->assertCreated()->assertJsonPath('data.versions.2.version_number', 3);
        $empty = BomVersion::factory()->create(['bom_header_id' => $header->id, 'version_number' => 9]);
        postJson("/api/boms/{$ulid}/versions/{$empty->ulid}/activate")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_version_empty');
    });

    test('versi milik header lain atau ULID rusak menghasilkan 404, izin edit/create ditegakkan', function () {
        versionedBomActor();
        $material = versionedBomProduct('raw_material');
        $ulidA = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        $ulidB = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        $versionOfB = (string) getJson("/api/boms/{$ulidB}")->json('data.versions.0.ulid');

        postJson("/api/boms/{$ulidA}/versions/{$versionOfB}/activate")->assertNotFound()->assertJsonPath('error_code', 'manufacturing.bom_version_not_found');
        postJson("/api/boms/{$ulidA}/versions/bukan-ulid/clone")->assertNotFound();

        Sanctum::actingAs(createTestUserWithPermissions(['bom']), ['*']);
        postJson("/api/boms/{$ulidB}/versions/{$versionOfB}/activate")->assertForbidden();
        postJson("/api/boms/{$ulidB}/versions/{$versionOfB}/clone")->assertForbidden();
    });

    test('aktivasi menolak versi yang membentuk siklus dengan BOM lain', function () {
        versionedBomActor();
        $a = versionedBomProduct('work_in_progress');
        $b = versionedBomProduct('work_in_progress');
        $material = versionedBomProduct('raw_material');

        $ulidA = versionedBomCreate($a, [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        versionedBomCreate($b, [['raw_material_id' => $a->id, 'quantity' => '1']], activate: false);

        // Data lama yang menyelinap: A -> B disuntik langsung ke versi draft A (melewati validasi API).
        $versionA = BomVersion::query()->whereHas('header', fn ($query) => $query->where('ulid', $ulidA))->firstOrFail();
        BillOfMaterial::factory()->create([
            'bom_version_id' => $versionA->id,
            'finished_product_id' => $a->id,
            'raw_material_id' => $b->id,
        ]);

        postJson("/api/boms/{$ulidA}/versions/{$versionA->ulid}/activate")
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_cycle_detected');
    });
});

describe('Lampiran bom_attachment', function () {
    beforeEach(function () {
        config()->set('uploads.disk', 'local');
        config()->set('uploads.chunks_disk', 'local');
        Storage::fake('local');
    });

    test('token chunk upload dipromosikan ke folder permanen di dalam transaksi dan sekali pakai', function () {
        $user = versionedBomActor();
        $material = versionedBomProduct('raw_material');
        $upload = completedChunkedUpload($user, 'bom_attachment', 'gambar-kerja.pdf', 'application/pdf', '%PDF-1.4 gambar kerja');

        $response = postJson('/api/boms', versionedBomPayload(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], [
            'attachment_upload_id' => $upload->id,
        ]))->assertCreated()->assertJsonPath('data.versions.0.has_attachment', true);

        $version = BomVersion::query()->where('ulid', $response->json('data.versions.0.ulid'))->firstOrFail();

        expect($version->attachment_path)->toStartWith('manufacturing/boms/')->toEndWith('.pdf')
            ->and(Storage::disk('local')->exists($version->attachment_path))->toBeTrue()
            ->and(ChunkedUpload::query()->find($upload->id)->used_at)->not->toBeNull()
            ->and($response->json('data.versions.0'))->not->toHaveKey('attachment_path');

        // Token yang sudah terpakai ditolak validasi (422), bukan 500.
        postJson('/api/boms', versionedBomPayload(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], [
            'attachment_upload_id' => $upload->id,
        ]))->assertStatus(422)->assertJsonValidationErrors('attachment_upload_id');
    });

    test('token purpose lain, milik orang lain, atau array ditolak; PUT mengganti lampiran draft', function () {
        $user = versionedBomActor();
        $material = versionedBomProduct('raw_material');
        $wrongPurpose = completedChunkedUpload($user, 'expense_receipt');
        $foreign = completedChunkedUpload(User::factory()->create(), 'bom_attachment', 'x.pdf', 'application/pdf', '%PDF');
        $line = [['raw_material_id' => $material->id, 'quantity' => '1']];

        foreach ([$wrongPurpose->id, $foreign->id, str_repeat('0', 26)] as $token) {
            postJson('/api/boms', versionedBomPayload(versionedBomProduct(), $line, ['attachment_upload_id' => $token]))
                ->assertStatus(422)->assertJsonValidationErrors('attachment_upload_id');
        }
        postJson('/api/boms', versionedBomPayload(versionedBomProduct(), $line, ['attachment_upload_id' => ['a']]))->assertStatus(422);

        $ulid = versionedBomCreate(versionedBomProduct(), $line, activate: false);
        $upload = completedChunkedUpload($user, 'bom_attachment', 'rev.csv', 'text/csv', "a,b\n1,2\n");

        putJson("/api/boms/{$ulid}", ['attachment_upload_id' => $upload->id])
            ->assertOk()->assertJsonPath('data.versions.0.has_attachment', true);
    });

    test('kegagalan siklus membatalkan promosi sehingga token tetap bisa dipakai ulang', function () {
        $user = versionedBomActor();
        $a = versionedBomProduct();
        $upload = completedChunkedUpload($user, 'bom_attachment', 'gambar.pdf', 'application/pdf', '%PDF-1.4');

        postJson('/api/boms', versionedBomPayload($a, [['raw_material_id' => $a->id, 'quantity' => '1']], ['attachment_upload_id' => $upload->id]))
            ->assertStatus(422);

        expect(ChunkedUpload::query()->find($upload->id)->used_at)->toBeNull()
            ->and(Storage::disk('local')->exists('tmp/uploads/' . $upload->id))->toBeTrue();
    });
});

describe('Migrasi 000043', function () {
    test('skema akhir: index penopang FK ada, UNIQUE lama dilepas, bom_version_id NOT NULL', function () {
        expect(Schema::hasIndex('bill_of_materials', 'bill_of_materials_finished_product_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('bill_of_materials', 'bom_version_finished_raw_unique'))->toBeTrue()
            ->and(Schema::hasIndex('bill_of_materials', 'bill_of_materials_finished_product_id_raw_material_id_unique'))->toBeFalse();

        $column = collect(Schema::getColumns('bill_of_materials'))->firstWhere('name', 'bom_version_id');
        expect($column['nullable'])->toBeFalse();

        $material = versionedBomProduct('raw_material');
        $version = BomVersion::factory()->create();

        expect(fn () => DB::table('bill_of_materials')->insert([
            'bom_version_id' => null, 'finished_product_id' => $version->header->finished_product_id,
            'raw_material_id' => $material->id, 'quantity' => 1, 'unit_id' => Unit::factory()->create()->id,
        ]))->toThrow(QueryException::class);

        BillOfMaterial::factory()->create(['bom_version_id' => $version->id, 'finished_product_id' => $version->header->finished_product_id, 'raw_material_id' => $material->id]);

        expect(fn () => BillOfMaterial::factory()->create(['bom_version_id' => $version->id, 'finished_product_id' => $version->header->finished_product_id, 'raw_material_id' => $material->id]))
            ->toThrow(QueryException::class);
    });

    test('backfill v1 idempoten untuk baris lama, down() aman dan up() ulang menyusun ulang', function () {
        $migration = versionedBomMigration();
        $finished = versionedBomProduct();
        $materialA = versionedBomProduct('raw_material');
        $materialB = versionedBomProduct('raw_material');
        $unit = Unit::factory()->create();

        // DDL memicu implicit commit di MariaDB: skema wajib dipulihkan dan state migrasi di-reset.
        try {
            $migration->down();

            expect(Schema::hasTable('bom_headers'))->toBeFalse()
                ->and(Schema::hasColumn('bill_of_materials', 'bom_version_id'))->toBeFalse()
                ->and(Schema::hasIndex('bill_of_materials', 'bill_of_materials_finished_product_id_raw_material_id_unique'))->toBeTrue();

            foreach ([$materialA, $materialB] as $index => $material) {
                DB::table('bill_of_materials')->insert([
                    'finished_product_id' => $finished->id, 'raw_material_id' => $material->id,
                    'quantity' => 2 + $index, 'waste_percentage' => 5, 'unit_id' => $unit->id,
                    'notes' => 'Baris lama ' . ($index + 1), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $migration->up();
            $migration->up();

            $header = BomHeader::query()->where('finished_product_id', $finished->id)->sole();
            $version = BomVersion::query()->where('bom_header_id', $header->id)->sole();

            expect($header->code)->toBe('BOM-' . $finished->code)
                ->and($header->ulid)->toHaveLength(26)
                ->and($header->is_active)->toBeTrue()
                ->and($version->version_number)->toBe(1)
                ->and($version->status)->toBe('active')
                ->and((string) $version->standard_batch_size)->toBe('1.0000')
                ->and(BillOfMaterial::query()->where('bom_version_id', $version->id)->count())->toBe(2)
                ->and(BillOfMaterial::query()->whereNull('bom_version_id')->count())->toBe(0)
                ->and(BomHeader::query()->count())->toBe(1);

            // down(): versi tambahan dipangkas ke satu versi per produk, UNIQUE lama pulih tanpa error 1553.
            $draft = BomVersion::factory()->create(['bom_header_id' => $header->id, 'version_number' => 2]);
            BillOfMaterial::factory()->create(['bom_version_id' => $draft->id, 'finished_product_id' => $finished->id, 'raw_material_id' => $materialA->id]);

            $migration->down();

            expect(DB::table('bill_of_materials')->where('finished_product_id', $finished->id)->count())->toBe(2)
                ->and(Schema::hasTable('bom_versions'))->toBeFalse()
                ->and(Schema::hasColumn('bill_of_materials', 'sequence'))->toBeFalse()
                ->and(Schema::hasIndex('bill_of_materials', 'bill_of_materials_finished_product_id_raw_material_id_unique'))->toBeTrue();
        } finally {
            $migration->up();
            RefreshDatabaseState::$migrated = false;
        }
    });
});

/**
 * Pengguna ber-cabang (cakupan satu cabang) dengan izin BOM penuh.
 */
function versionedBomBranchActor(Branch $branch): User
{
    $user = createTestUserWithPermissions(['bom', 'bom.create', 'bom.edit', 'bom.delete']);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Menyuntik sisi BOM langsung ke DB (melewati validasi API) untuk membangun data lama/korup.
 *
 * @param  list<Product>  $children
 */
function versionedBomInject(Product $parent, array $children, string $status = BomVersion::STATUS_DRAFT): BomVersion
{
    $header = BomHeader::factory()->create(['finished_product_id' => $parent->id]);
    $version = BomVersion::factory()->create(['bom_header_id' => $header->id, 'status' => $status]);

    foreach ($children as $child) {
        BillOfMaterial::factory()->create([
            'bom_version_id' => $version->id,
            'finished_product_id' => $parent->id,
            'raw_material_id' => $child->id,
        ]);
    }

    return $version;
}

describe('Review #1085: kedalaman & siklus', function () {
    test('kedalaman top-down: menambah komponen di bawah rantai 10 tingkat ditolak 422', function () {
        versionedBomActor();
        $chain = collect(range(0, 11))->map(fn (): Product => versionedBomProduct('work_in_progress'))->all();

        // P0 -> P1 -> ... -> P10 dibangun dari atas (10 sisi, tepat batas).
        for ($index = 0; $index <= 9; $index++) {
            versionedBomCreate($chain[$index], [['raw_material_id' => $chain[$index + 1]->id, 'quantity' => '1']], activate: false);
        }

        postJson('/api/boms', versionedBomPayload($chain[10], [['raw_material_id' => $chain[11]->id, 'quantity' => '1']]))
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_depth_exceeded');
        $this->assertDatabaseMissing('bom_headers', ['finished_product_id' => $chain[10]->id]);

        expect(app(BomCycleDetector::class)->maxAncestorDepth($chain[10]->id))->toBe(10)
            // Header P0 dikecualikan (sisinya diganti kandidat): rantai induk tersisa P1..P9 = 9 tingkat.
            ->and(app(BomCycleDetector::class)->maxAncestorDepth($chain[10]->id, (int) BomHeader::query()->where('finished_product_id', $chain[0]->id)->value('id')))->toBe(9);
    });

    test('siklus pada cabang sibling belakangan tetap dilaporkan sebagai siklus, bukan kedalaman', function () {
        $x = versionedBomProduct('work_in_progress');
        $y = versionedBomProduct('work_in_progress');
        $s = versionedBomProduct('work_in_progress');
        $chain = collect(range(0, 11))->map(fn (): Product => versionedBomProduct('work_in_progress'))->all();

        // Y -> [D0, S]; D0 -> D1 -> ... -> D11 (lebih dalam dari batas); S -> X.
        for ($index = 0; $index <= 10; $index++) {
            versionedBomInject($chain[$index], [$chain[$index + 1]]);
        }
        versionedBomInject($y, [$chain[0], $s]);
        versionedBomInject($s, [$x]);

        try {
            app(BomCycleDetector::class)->assertValid($x->id, [$y->id]);
            $this->fail('Siklus X -> Y -> S -> X seharusnya ditolak.');
        } catch (ApiErrorException $exception) {
            expect($exception->errorCode)->toBe('manufacturing.bom_cycle_detected');
        }
    });

    test('klon versi arsip yang kini membentuk siklus ditolak 422 dan tidak membuat draft', function () {
        versionedBomActor();
        $a = versionedBomProduct('work_in_progress');
        $b = versionedBomProduct('work_in_progress');
        $material = versionedBomProduct('raw_material');

        $ulidA = versionedBomCreate($a, [['raw_material_id' => $b->id, 'quantity' => '1']]);
        $versions = fn () => getJson("/api/boms/{$ulidA}")->json('data.versions');
        $v1 = (string) $versions()[0]['ulid'];

        // v1 aktif -> klon v2 draft, ganti komponen, aktifkan v2 (v1 diarsipkan).
        postJson("/api/boms/{$ulidA}/versions/{$v1}/clone")->assertCreated();
        $v2 = (string) $versions()[1]['ulid'];
        putJson("/api/boms/{$ulidA}", ['version_ulid' => $v2, 'lines' => [['raw_material_id' => $material->id, 'quantity' => '1']]])->assertOk();
        postJson("/api/boms/{$ulidA}/versions/{$v2}/activate")->assertOk();

        // B -> A kini valid karena sisi arsip A -> B diabaikan.
        versionedBomCreate($b, [['raw_material_id' => $a->id, 'quantity' => '1']], activate: false);

        postJson("/api/boms/{$ulidA}/versions/{$v1}/clone")
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_cycle_detected');
        expect(BomVersion::query()->whereHas('header', fn ($query) => $query->where('ulid', $ulidA))->count())->toBe(2);
    });
});

describe('Review #1085: cakupan cabang', function () {
    test('PUT branch_id null oleh pengguna ber-cabang 403 dan BOM tetap milik cabangnya', function () {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $header = BomHeader::factory()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id]);
        versionedBomBranchActor($branch);

        putJson("/api/boms/{$header->ulid}", ['branch_id' => null])->assertForbidden();
        putJson("/api/boms/{$header->ulid}", ['branch_id' => $other->id])->assertForbidden();
        putJson("/api/boms/{$header->ulid}", ['branch_id' => $branch->id, 'name' => 'Nama Cabang'])->assertOk();

        expect($header->refresh()->branch_id)->toBe($branch->id)
            ->and($header->name)->toBe('Nama Cabang');
    });

    test('POST branch_id null oleh pengguna ber-cabang memakai perusahaan cabangnya, bukan Perusahaan 1, sehingga kode yang sama di perusahaan lain lolos', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create(['company_id' => Company::factory()]);
        BomHeader::factory()->create(['code' => 'BOM-DUP', 'branch_id' => $branchA->id, 'company_id' => $branchA->company_id]);
        versionedBomBranchActor($branchB);
        $material = versionedBomProduct('raw_material', branch: $branchB);

        postJson('/api/boms', versionedBomPayload(versionedBomProduct(branch: $branchB), [['raw_material_id' => $material->id, 'quantity' => '1']], [
            'code' => 'BOM-DUP',
            'branch_id' => null,
        ]))->assertCreated()
            ->assertJsonPath('data.company_id', $branchB->company_id)
            ->assertJsonPath('data.branch.id', $branchB->id);

        // Kode yang sama di perusahaan yang sama tetap ditolak 422 dengan kunci terjemahan datar.
        postJson('/api/boms', versionedBomPayload(versionedBomProduct(branch: $branchB), [['raw_material_id' => $material->id, 'quantity' => '1']], [
            'code' => 'BOM-DUP',
            'branch_id' => null,
        ]))->assertUnprocessable()->assertJsonValidationErrors('code');
    });

    test('pengguna tanpa batas cabang memindahkan BOM antar cabang satu perusahaan: company_id header dan baris tetap sinkron', function () {
        versionedBomActor();
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $branchB = Branch::factory()->create(['company_id' => $company->id]);
        $material = versionedBomProduct('raw_material');
        $ulid = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], ['branch_id' => $branchA->id], activate: false);

        putJson("/api/boms/{$ulid}", ['branch_id' => $branchB->id])->assertOk()
            ->assertJsonPath('data.company_id', $company->id);

        $header = BomHeader::query()->where('ulid', $ulid)->firstOrFail();
        expect($header->branch_id)->toBe($branchB->id)
            ->and($header->company_id)->toBe($company->id)
            ->and(BillOfMaterial::query()->whereIn('bom_version_id', $header->versions()->select('id'))->pluck('company_id')->unique()->all())->toBe([$company->id]);
    });

    test('memindahkan BOM ke cabang perusahaan lain ditolak 403 company.scope_forbidden tanpa mengubah data (T4D-PR3b)', function () {
        versionedBomActor();
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create(['company_id' => Company::factory()]);
        $material = versionedBomProduct('raw_material');
        $ulid = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], ['branch_id' => $branchA->id], activate: false);

        putJson("/api/boms/{$ulid}", ['branch_id' => $branchB->id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $header = BomHeader::query()->where('ulid', $ulid)->firstOrFail();
        expect($header->branch_id)->toBe($branchA->id)->and($header->company_id)->toBe($branchA->company_id);
    });

    test('explode: gudang lintas cabang 403 dan tanpa gudang tidak membocorkan biaya cabang lain', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $warehouseA = Warehouse::factory()->create(['branch_id' => $branchA->id]);
        $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id]);
        $finished = versionedBomProduct();
        $material = versionedBomProduct('raw_material', '50.00');

        versionedBomBranchActor($branchA);
        $ulid = versionedBomCreate($finished, [['raw_material_id' => $material->id, 'quantity' => '1']], ['branch_id' => $branchA->id]);

        StockMovement::factory()->create([
            'product_id' => $material->id, 'warehouse_id' => $warehouseB->id, 'movement_type' => 'goods_receipt',
            'average_cost_after' => '9999.00', 'moved_at' => now()->subDay(),
        ]);

        getJson("/api/boms/{$ulid}/explode?warehouse_id={$warehouseB->id}")->assertForbidden();

        // Tanpa gudang: pergerakan gudang cabang B diabaikan, jatuh ke products.cost.
        getJson("/api/boms/{$ulid}/explode")->assertOk()
            ->assertJsonPath('data.raw_materials.0.unit_cost', '50.00')
            ->assertJsonPath('data.total_material_cost', '50.00');

        StockMovement::factory()->create([
            'product_id' => $material->id, 'warehouse_id' => $warehouseA->id, 'movement_type' => 'goods_receipt',
            'average_cost_after' => '70.00', 'moved_at' => now()->subHour(),
        ]);

        getJson("/api/boms/{$ulid}/explode")->assertOk()->assertJsonPath('data.raw_materials.0.unit_cost', '70.00');
        getJson("/api/boms/{$ulid}/explode?warehouse_id={$warehouseA->id}")->assertOk()->assertJsonPath('data.total_material_cost', '70.00');
    });
});

describe('Review #1085: siklus hidup versi', function () {
    test('versi aktif -> archive (idempoten) -> DELETE BOM berhasil', function () {
        versionedBomActor();
        $material = versionedBomProduct('raw_material');
        $ulid = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']]);
        $versionUlid = (string) getJson("/api/boms/{$ulid}")->json('data.versions.0.ulid');

        deleteJson("/api/boms/{$ulid}")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_active_locked');

        postJson("/api/boms/{$ulid}/versions/{$versionUlid}/archive")->assertOk()
            ->assertJsonPath('data.versions.0.status', 'archived')
            ->assertJsonPath('data.active_version_number', null);
        postJson("/api/boms/{$ulid}/versions/{$versionUlid}/archive")->assertOk()->assertJsonPath('data.versions.0.status', 'archived');

        deleteJson("/api/boms/{$ulid}")->assertNoContent();
        $this->assertDatabaseMissing('bom_headers', ['ulid' => $ulid]);
    });

    test('archive menegakkan izin edit, versi milik header lain 404', function () {
        versionedBomActor();
        $material = versionedBomProduct('raw_material');
        $ulidA = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']]);
        $ulidB = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']]);
        $versionOfB = (string) getJson("/api/boms/{$ulidB}")->json('data.versions.0.ulid');

        postJson("/api/boms/{$ulidA}/versions/{$versionOfB}/archive")->assertNotFound()->assertJsonPath('error_code', 'manufacturing.bom_version_not_found');

        Sanctum::actingAs(createTestUserWithPermissions(['bom']), ['*']);
        postJson("/api/boms/{$ulidB}/versions/{$versionOfB}/archive")->assertForbidden();
    });
});

describe('Review #1085: costing Rev. 2 & skema', function () {
    test('explode menghitung overhead per batch dan total_cost = material + overhead', function () {
        versionedBomActor();
        $material = versionedBomProduct('raw_material', '10.00');
        $ulid = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '2']], [
            'standard_batch_size' => '4',
            'standard_overhead_cost' => '100',
        ]);

        // required = 2 * 10 / 4 = 5 ; material = 50.00 ; overhead = 100 * 10 / 4 = 250.00
        getJson("/api/boms/{$ulid}/explode?quantity=10")->assertOk()
            ->assertJsonPath('data.bom.standard_batch_size', '4.0000')
            ->assertJsonPath('data.bom.standard_overhead_cost', '100.00')
            ->assertJsonPath('data.total_material_cost', '50.00')
            ->assertJsonPath('data.overhead_cost', '250.00')
            ->assertJsonPath('data.total_cost', '300.00');
    });

    test('overhead tidak valid ditolak tanpa HTTP 500 dan kolom company_id tanpa default buta 1', function () {
        versionedBomActor();
        $material = versionedBomProduct('raw_material');
        $line = ['raw_material_id' => $material->id, 'quantity' => '1'];

        foreach (['-1', '1e3', '1.234', ['1']] as $value) {
            postJson('/api/boms', versionedBomPayload(versionedBomProduct(), [$line], ['standard_overhead_cost' => $value]))
                ->assertStatus(422)->assertJsonValidationErrors('standard_overhead_cost');
        }

        foreach (['bom_headers', 'bill_of_materials'] as $table) {
            expect(collect(Schema::getColumns($table))->firstWhere('name', 'company_id')['default'])->toBeIn([null, 'NULL']);
        }
    });
});

describe('Review #1085: rentang tanggal & kode unik', function () {
    test('PUT mengosongkan tanggal null tidak gagal terhadap nilai lama, draft terbaru dipakai tanpa version_ulid', function () {
        versionedBomActor();
        $material = versionedBomProduct('raw_material');
        $ulid = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], [
            'effective_from' => '2027-01-01', 'effective_to' => '2027-12-31',
        ], activate: false);

        putJson("/api/boms/{$ulid}", ['effective_to' => '2026-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('effective_to');

        putJson("/api/boms/{$ulid}", ['effective_from' => '2028-01-01', 'effective_to' => null])->assertOk()
            ->assertJsonPath('data.versions.0.effective_from', '2028-01-01')
            ->assertJsonPath('data.versions.0.effective_to', null);

        putJson("/api/boms/{$ulid}", ['effective_from' => null, 'effective_to' => '2020-01-01'])->assertOk()
            ->assertJsonPath('data.versions.0.effective_from', null);
    });

    test('PUT dengan version_ulid milik header lain 404 manufacturing.bom_version_not_found', function () {
        versionedBomActor();
        $material = versionedBomProduct('raw_material');
        $ulidA = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        $ulidB = versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $material->id, 'quantity' => '1']], activate: false);
        $versionOfB = (string) getJson("/api/boms/{$ulidB}")->json('data.versions.0.ulid');

        putJson("/api/boms/{$ulidA}", ['version_ulid' => $versionOfB, 'notes' => 'x'])
            ->assertNotFound()->assertJsonPath('error_code', 'manufacturing.bom_version_not_found');
    });

    test('kode unik per perusahaan; tabrakan konkuren di DB menjadi 422 pada field code', function () {
        versionedBomActor(['view_all_companies']);
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create(['company_id' => Company::factory()]);
        $material = versionedBomProduct('raw_material');
        $line = [['raw_material_id' => $material->id, 'quantity' => '1']];

        postJson('/api/boms', versionedBomPayload(versionedBomProduct(), $line, ['code' => 'BOM-DUP', 'branch_id' => $branchA->id]))->assertCreated();
        postJson('/api/boms', versionedBomPayload(versionedBomProduct(), $line, ['code' => 'BOM-DUP', 'branch_id' => $branchA->id]))
            ->assertStatus(422)->assertJsonValidationErrors('code');
        // Perusahaan berbeda boleh memakai kode yang sama (unique komposit company_id + code).
        $lineB = [['raw_material_id' => versionedBomProduct('raw_material', branch: $branchB)->id, 'quantity' => '1']];
        postJson('/api/boms', versionedBomPayload(versionedBomProduct(branch: $branchB), $lineB, ['code' => 'BOM-DUP', 'branch_id' => $branchB->id]), ['X-Company-Id' => (string) $branchB->company_id])->assertCreated();

        // Simulasi race: validasi lolos (cek unique dilewati) tetapi INSERT menabrak unique DB.
        $action = app(SaveBomAction::class);
        $data = versionedBomPayload(versionedBomProduct(), $line, ['code' => 'BOM-DUP', 'branch_id' => $branchA->id]);
        $data['lines'] = $line;

        expect(fn () => $action->create($data, null))->toThrow(ValidationException::class);
    });
});

describe('ringkasan KPI daftar BOM (#1087)', function () {
    test('index memuat summary total BOM, versi aktif/draf, dan rata-rata komponen', function () {
        versionedBomActor();
        $rawA = versionedBomProduct('raw_material', '100.00');
        $rawB = versionedBomProduct('raw_material', '200.00');

        versionedBomCreate(versionedBomProduct(), [
            ['raw_material_id' => $rawA->id, 'quantity' => '1'],
            ['raw_material_id' => $rawB->id, 'quantity' => '2'],
        ]);
        versionedBomCreate(versionedBomProduct(), [['raw_material_id' => $rawA->id, 'quantity' => '1']], activate: false);

        $summary = getJson('/api/boms')->assertOk()->json('summary');

        expect($summary)->toBe([
            'total_boms' => 2,
            'active_versions' => 1,
            'draft_versions' => 1,
            'avg_components' => '2.0',
        ]);
    });
});

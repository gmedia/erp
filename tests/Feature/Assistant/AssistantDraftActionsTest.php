<?php

use App\Exceptions\ApiErrorException;
use App\Models\Asset;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use App\Models\VehicleLoan;
use App\Models\VehicleUnit;
use App\Services\Assistant\AssistantOrchestrator;
use App\Services\Assistant\AssistantTurnStreamBuffer;
use App\Services\Assistant\Llm\FakeLlmClient;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function () {
    Cache::flush();
    config(['assistant.lock_store' => '']);
    Setting::set('assistant_supports_tools', true);
});

/** Nama tool draft F2 (T2D-PR4). */
const DRAFT_TOOL_NAMES = ['draft_vehicle_loan', 'draft_purchase_request', 'draft_sales_quotation', 'draft_sales_order'];

/** Kunci PII yang tidak boleh muncul di prefill maupun ringkasan. */
const DRAFT_PII_KEYS = ['nik', 'npwp', 'email', 'phone', 'address'];

/**
 * Hitung baris tabel bisnis yang TIDAK boleh berubah oleh draft.
 *
 * @return array<string, int>
 */
function draftBusinessCounts(): array
{
    return [
        'vehicle_loans' => DB::table('vehicle_loans')->count(),
        'purchase_requests' => DB::table('purchase_requests')->count(),
        'sales_quotations' => DB::table('sales_quotations')->count(),
        'sales_orders' => DB::table('sales_orders')->count(),
        'customers' => DB::table('customers')->count(),
        'products' => DB::table('products')->count(),
    ];
}

/**
 * User dengan employee, Employment aktif di $branch, dan izin yang diberikan. Mandiri per test.
 *
 * @param  list<string>  $permissions
 */
function draftUser(array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => $name, 'guard_name' => 'web'],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user->refresh();
}

/** Registri produksi (satu-satunya jalur eksekusi tool). */
function draftInvoke(string $tool, User $user, array $args = []): array
{
    return app(ToolRegistry::class)->invoke($tool, $user, $args)->data;
}

/** Produk aktif dengan kode dan nama eksplisit dalam cabang (atau global bila null). */
function draftProduct(string $code, string $name, ?Branch $branch, string $sellingPrice = '150000.00'): Product
{
    return Product::factory()->create([
        'code' => $code,
        'name' => $name,
        'status' => 'active',
        'branch_id' => $branch?->id,
        'unit_id' => Unit::query()->firstOrCreate(['name' => 'Buah'], ['symbol' => 'bh'])->id,
        'cost' => '100000.00',
        'selling_price' => $sellingPrice,
    ]);
}

/** Pelanggan dengan nama dan PII eksplisit (untuk uji kebocoran). */
function draftCustomer(string $name, Branch $branch): Customer
{
    // Email unik per pemanggilan: dua pelanggan dalam satu test tidak boleh bertabrakan di customers_email_unique.
    return Customer::factory()->create([
        'name' => $name,
        'branch_id' => $branch->id,
        'email' => 'budi.santoso+' . Str::random(8) . '@example.com',
        'phone' => '081234567890',
        'address' => 'Jl. Melati No. 12',
        'nik' => '3271010101010001',
        'npwp_16' => '0123456789012345',
    ]);
}

/** Izin minimal per tool draft. */
function draftPermFor(string $tool): array
{
    return match ($tool) {
        'draft_vehicle_loan' => ['vehicle_loan.request'],
        'draft_purchase_request' => ['purchase_request.create'],
        'draft_sales_quotation' => ['sales_quotation.create'],
        'draft_sales_order' => ['sales_order.create'],
    };
}

/**
 * Pastikan struktur draft kanonik dan tidak memuat PII.
 *
 * @param  array<string, mixed>  $data
 */
function expectCanonicalDraft(array $data, string $type, string $route): void
{
    expect($data)->toHaveKeys(['draft_action', 'persisted', 'note'])
        ->and($data['persisted'])->toBeFalse()
        ->and($data['draft_action'])->toHaveKeys(['type', 'title', 'target_route', 'prefill', 'summary_lines', 'warnings'])
        ->and($data['draft_action']['type'])->toBe($type)
        ->and($data['draft_action']['target_route'])->toBe($route);

    $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE);

    foreach (DRAFT_PII_KEYS as $key) {
        expect($json)->not->toContain('"' . $key . '"');
    }

    expect($json)->not->toContain('budi.santoso@example.com')
        ->and($json)->not->toContain('081234567890')
        ->and($json)->not->toContain('3271010101010001')
        ->and($json)->not->toContain('0123456789012345')
        ->and($json)->not->toContain('Jl. Melati No. 12');
}

/** Satu percakapan dengan pertanyaan user dan pesan asisten running. */
function draftTurn(User $user, string $question, ?array $pageContext = null): AssistantMessage
{
    $conversation = AssistantConversation::factory()->create([
        'user_id' => $user->id,
        'locale' => 'id',
        'page_context' => $pageContext,
    ]);

    AssistantMessage::factory()->fromUser()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'content' => $question,
        'status' => AssistantMessage::STATUS_DONE,
    ]);

    return AssistantMessage::factory()->fromAssistant()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'content' => null,
        'status' => AssistantMessage::STATUS_RUNNING,
        'tokens_in' => 0,
        'tokens_out' => 0,
    ]);
}

// ---------------------------------------------------------------------------
// 1. Struktur draft kanonik + zero auto-write (per tool)
// ---------------------------------------------------------------------------

test('draft_purchase_request menghasilkan draft kanonik tanpa menulis tabel bisnis', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['purchase_request.create'], $branch);
    $product = draftProduct('PRD-PR-001', 'Kertas HVS A4', $branch);
    $before = draftBusinessCounts();

    $data = draftInvoke('draft_purchase_request', $user, [
        'items' => [['product_query' => 'PRD-PR-001', 'quantity' => 5]],
        'priority' => 'high',
        'required_date' => '2027-01-15',
    ]);

    expectCanonicalDraft($data, 'purchase_request', '/purchase-requests');

    expect($data['draft_action']['prefill']['items'][0]['product_id'])->toBe($product->id)
        ->and($data['draft_action']['prefill']['priority'])->toBe('high')
        ->and($data['draft_action']['warnings'])->toBe([])
        ->and(draftBusinessCounts())->toBe($before);
});

test('draft_sales_quotation menghasilkan draft kanonik tanpa menulis tabel bisnis', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['sales_quotation.create'], $branch);
    $customer = draftCustomer('Budi Santoso', $branch);
    draftProduct('PRD-SQ-001', 'Kursi Kantor Ergonomis', $branch, '450000.00');
    $before = draftBusinessCounts();

    $data = draftInvoke('draft_sales_quotation', $user, [
        'customer_query' => 'Budi Santoso',
        'valid_until' => '2027-02-28',
        'items' => [['product_query' => 'PRD-SQ-001', 'quantity' => 2]],
    ]);

    expectCanonicalDraft($data, 'sales_quotation', '/sales-quotations');

    expect($data['draft_action']['prefill']['customer_id'])->toBe($customer->id)
        ->and($data['draft_action']['prefill']['items'][0]['unit_price'])->toBe('450000.00')
        ->and(draftBusinessCounts())->toBe($before);
});

test('draft_sales_order menghasilkan draft kanonik tanpa menulis tabel bisnis', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['sales_order.create'], $branch);
    $customer = draftCustomer('Siti Rahayu', $branch);
    draftProduct('PRD-SO-001', 'Printer Laser Monokrom', $branch, '2100000.00');
    $before = draftBusinessCounts();

    $data = draftInvoke('draft_sales_order', $user, [
        'customer_query' => 'Siti Rahayu',
        'delivery_date' => '2027-03-10',
        'items' => [['product_query' => 'PRD-SO-001', 'quantity' => 1, 'unit_price' => 1950000]],
    ]);

    expectCanonicalDraft($data, 'sales_order', '/sales-orders');

    expect($data['draft_action']['prefill']['customer_id'])->toBe($customer->id)
        ->and($data['draft_action']['prefill']['items'][0]['unit_price'])->toBe('1950000')
        ->and(draftBusinessCounts())->toBe($before);
});

test('draft_vehicle_loan mencocokkan unit kendaraan aktif dalam cabang tanpa menulis vehicle_loans', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['vehicle_loan.request'], $branch);
    $asset = Asset::factory()->create(['branch_id' => $branch->id, 'name' => 'Toyota Avanza']);
    $unit = VehicleUnit::factory()->create(['asset_id' => $asset->id, 'plate_number' => 'B 1234 XYZ', 'is_active' => true]);
    $before = draftBusinessCounts();

    $data = draftInvoke('draft_vehicle_loan', $user, [
        'vehicle_query' => 'B 1234 XYZ',
        'start_date' => '2027-04-01',
        'end_date' => '2027-04-03',
        'purpose' => 'Kunjungan pelanggan ke Bekasi',
    ]);

    expectCanonicalDraft($data, 'vehicle_loan', '/vehicle-loans/request');

    expect($data['draft_action']['prefill']['vehicle_unit_id'])->toBe($unit->id)
        ->and($data['draft_action']['prefill']['start_at'])->toBe('2027-04-01')
        ->and($data['draft_action']['prefill']['purpose'])->toBe('Kunjungan pelanggan ke Bekasi')
        ->and(VehicleLoan::query()->count())->toBe($before['vehicle_loans'])
        ->and(draftBusinessCounts())->toBe($before);
});

test('keempat draft tool memakai persisted false dan tidak pernah membuat baris bisnis', function (string $tool) {
    $branch = Branch::factory()->create();
    $user = draftUser(draftPermFor($tool), $branch);
    $before = draftBusinessCounts();

    $data = draftInvoke($tool, $user, []);

    expect($data['persisted'])->toBeFalse()
        ->and($data['draft_action']['warnings'])->toBeArray()
        ->and(draftBusinessCounts())->toBe($before);
})->with(DRAFT_TOOL_NAMES);

// ---------------------------------------------------------------------------
// 2. Zero auto-write end-to-end lewat AssistantOrchestrator
// ---------------------------------------------------------------------------

test('giliran orkestrator dengan tool draft tidak menambah baris tabel bisnis', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['purchase_request.create'], $branch);
    draftProduct('PRD-ORC-001', 'Tinta Printer', $branch);
    $message = draftTurn($user, 'buatkan draft permintaan pembelian tinta printer 3 unit');
    $before = draftBusinessCounts();

    $llm = (new FakeLlmClient)
        ->pushToolCall('draft_purchase_request', ['items' => [['product_query' => 'PRD-ORC-001', 'quantity' => 3]]], 'call_draft')
        ->pushResponse('Draf permintaan pembelian sudah disiapkan. Tinjau dan kirim formulirnya.', 'stop');

    app()->instance(LlmClient::class, $llm);

    app(AssistantOrchestrator::class)->run($message, $user);

    expect(draftBusinessCounts())->toBe($before);
});

// ---------------------------------------------------------------------------
// 3. Orkestrator: draft tersimpan, event tersiar, API menampilkan
// ---------------------------------------------------------------------------

test('tool call draft_purchase_request menyimpan draft_actions, memancarkan event, dan tampil di API', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['purchase_request.create', 'assistant.use'], $branch);
    draftProduct('PRD-API-001', 'Kertas Thermal', $branch);
    $message = draftTurn($user, 'buatkan draft permintaan pembelian kertas thermal');

    $llm = (new FakeLlmClient)
        ->pushToolCall('draft_purchase_request', ['items' => [['product_query' => 'PRD-API-001', 'quantity' => 10]]], 'call_api')
        ->pushResponse('Draf sudah siap.', 'stop');

    app()->instance(LlmClient::class, $llm);
    app(AssistantOrchestrator::class)->run($message, $user);

    $message->refresh();

    expect($message->status)->toBe(AssistantMessage::STATUS_DONE)
        ->and($message->draft_actions)->toHaveCount(1)
        ->and($message->draft_actions[0]['type'])->toBe('purchase_request')
        ->and($message->draft_actions[0]['target_route'])->toBe('/purchase-requests');

    $events = app(AssistantTurnStreamBuffer::class)->since((string) $message->ulid);
    $draftEvents = array_values(array_filter($events, fn (array $event): bool => $event['type'] === 'draft_action'));

    expect($draftEvents)->toHaveCount(1)
        ->and($draftEvents[0]['payload']['type'])->toBe('purchase_request');

    Sanctum::actingAs($user);

    $stream = $this->getJson('/api/assistant/messages/' . $message->ulid . '/stream')->assertOk();
    expect($stream->json('draft_actions.0.type'))->toBe('purchase_request')
        ->and($stream->json('events.0.type'))->toBe('started');

    $conversation = $this->getJson('/api/assistant/conversations/' . $message->conversation->ulid)->assertOk();
    $assistantRow = collect($conversation->json('messages'))->firstWhere('ulid', $message->ulid);

    expect($assistantRow['draft_actions'][0]['type'])->toBe('purchase_request');
});

test('giliran non-draft menyimpan draft_actions null dan API mengembalikan array kosong', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['assistant.use'], $branch);
    $message = draftTurn($user, 'halo apa kabar');

    $llm = (new FakeLlmClient)->pushResponse('Halo, ada yang bisa dibantu?', 'stop');

    app()->instance(LlmClient::class, $llm);
    app(AssistantOrchestrator::class)->run($message, $user);

    $message->refresh();

    expect($message->draft_actions)->toBeNull();

    Sanctum::actingAs($user);

    $this->getJson('/api/assistant/messages/' . $message->ulid . '/stream')
        ->assertOk()
        ->assertJsonPath('draft_actions', []);
});

// ---------------------------------------------------------------------------
// 4. RBAC ketat
// ---------------------------------------------------------------------------

test('user tanpa izin create ditolak 403 dan tool draft tidak muncul di toolsForUser', function (string $tool) {
    $branch = Branch::factory()->create();
    $user = draftUser([], $branch);
    $registry = app(ToolRegistry::class);

    $visible = collect($registry->toolsForUser($user))->pluck('function.name')->all();

    expect($visible)->not->toContain($tool);

    $registry->invoke($tool, $user, []);
})->with(DRAFT_TOOL_NAMES)->throws(ApiErrorException::class);

test('draft tool tampil di toolsForUser bagi user yang memiliki izin create', function (string $tool) {
    $branch = Branch::factory()->create();
    $user = draftUser(draftPermFor($tool), $branch);

    $visible = collect(app(ToolRegistry::class)->toolsForUser($user))->pluck('function.name')->all();

    expect($visible)->toContain($tool);
})->with(DRAFT_TOOL_NAMES);

test('definisi tool draft menutup properti tambahan di inputSchema', function (string $tool) {
    $schema = app(ToolRegistry::class)->get($tool)->inputSchema();

    expect($schema['additionalProperties'])->toBeFalse();
})->with(DRAFT_TOOL_NAMES);

// ---------------------------------------------------------------------------
// 5. Isolasi cabang & zero PII
// ---------------------------------------------------------------------------

test('pelanggan cabang B tidak pernah diresolusi oleh user cabang A', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $userA = draftUser(['sales_quotation.create'], $branchA);
    $customerB = draftCustomer('Rudi Hartono', $branchB);

    $data = draftInvoke('draft_sales_quotation', $userA, ['customer_query' => 'Rudi Hartono']);

    expect($data['draft_action']['prefill']['customer_id'])->toBeNull()
        ->and($data['draft_action']['prefill']['customer_id'])->not->toBe($customerB->id)
        ->and($data['draft_action']['warnings'])->toContain('Pelanggan "Rudi Hartono" tidak ditemukan di cabang Anda. Pilih pelanggan di formulir.');

    expectCanonicalDraft($data, 'sales_quotation', '/sales-quotations');
});

test('pelanggan cabang B tidak pernah diresolusi oleh user cabang A pada draft sales order', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $userA = draftUser(['sales_order.create'], $branchA);
    draftCustomer('Dewi Lestari', $branchB);

    $data = draftInvoke('draft_sales_order', $userA, ['customer_query' => 'Dewi Lestari']);

    expect($data['draft_action']['prefill']['customer_id'])->toBeNull()
        ->and($data['draft_action']['warnings'])->not->toBe([]);
});

test('pelanggan cabang A diresolusi untuk user cabang A dan prefill tanpa PII', function () {
    $branchA = Branch::factory()->create();
    $customerA = draftCustomer('Agus Wijaya', $branchA);
    $userA = draftUser(['sales_order.create'], $branchA);

    $data = draftInvoke('draft_sales_order', $userA, ['customer_query' => 'Agus Wijaya']);

    expect($data['draft_action']['prefill']['customer_id'])->toBe($customerA->id)
        ->and($data['draft_action']['prefill'])->not->toHaveKeys(DRAFT_PII_KEYS);

    expectCanonicalDraft($data, 'sales_order', '/sales-orders');
});

test('produk cabang B tidak diresolusi oleh user cabang A', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $userA = draftUser(['purchase_request.create'], $branchA);
    draftProduct('PRD-ISO-B', 'Produk Khusus Cabang B', $branchB);

    $data = draftInvoke('draft_purchase_request', $userA, [
        'items' => [['product_query' => 'PRD-ISO-B', 'quantity' => 1]],
    ]);

    expect($data['draft_action']['prefill']['items'])->toBe([])
        ->and($data['draft_action']['warnings'])->toContain('Item 1: produk "PRD-ISO-B" tidak ditemukan di cabang Anda.');
});

test('user view_all_branches dapat meresolusi pelanggan lintas cabang', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $customerB = draftCustomer('Maya Sari', $branchB);
    $admin = draftUser(['sales_quotation.create', 'view_all_branches'], $branchA);

    $data = draftInvoke('draft_sales_quotation', $admin, ['customer_query' => 'Maya Sari']);

    expect($data['draft_action']['prefill']['customer_id'])->toBe($customerB->id);
});

test('user tanpa employment aktif ditolak 403 oleh draft tool', function () {
    $user = draftUser(['sales_order.create']);

    draftInvoke('draft_sales_order', $user, []);
})->throws(ApiErrorException::class);

// ---------------------------------------------------------------------------
// 6. Produk tidak ditemukan / ambigu -> warning tanpa crash
// ---------------------------------------------------------------------------

test('produk tidak ditemukan menghasilkan warning jelas tanpa crash', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['sales_order.create'], $branch);

    $data = draftInvoke('draft_sales_order', $user, [
        'items' => [['product_query' => 'TIDAK-ADA-XYZ', 'quantity' => 2]],
    ]);

    expect($data['draft_action']['prefill']['items'])->toBe([])
        ->and($data['draft_action']['warnings'])->toContain('Item 1: produk "TIDAK-ADA-XYZ" tidak ditemukan di cabang Anda.');
});

test('produk ambigu (lebih dari satu kecocokan LIKE) menghasilkan warning, bukan pilihan acak', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['sales_quotation.create'], $branch);
    draftProduct('PRD-AMB-1', 'Kabel Ethernet Cat6', $branch);
    draftProduct('PRD-AMB-2', 'Kabel Ethernet Cat5', $branch);

    $data = draftInvoke('draft_sales_quotation', $user, [
        'items' => [['product_query' => 'Kabel Ethernet', 'quantity' => 1]],
    ]);

    expect($data['draft_action']['prefill']['items'])->toBe([])
        ->and($data['draft_action']['warnings'])->toContain('Item 1: produk "Kabel Ethernet" ditemukan lebih dari satu. Pilih produk di formulir.');
});

test('kuantitas tidak valid dan item kosong menjadi warning, item lain tetap diproses', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['purchase_request.create'], $branch);
    draftProduct('PRD-OK-001', 'Pensil Mekanik', $branch);

    $data = draftInvoke('draft_purchase_request', $user, [
        'items' => [
            ['product_query' => 'PRD-OK-001', 'quantity' => 0],
            ['product_query' => '   ', 'quantity' => 1],
            ['product_query' => 'PRD-OK-001', 'quantity' => 4],
        ],
    ]);

    expect($data['draft_action']['prefill']['items'])->toHaveCount(1)
        ->and($data['draft_action']['prefill']['items'][0]['quantity'])->toBe('4')
        ->and($data['draft_action']['warnings'])->toContain('Item 1: jumlah tidak valid. Isi jumlah positif di formulir.')
        ->and($data['draft_action']['warnings'])->toContain('Item 2: nama atau kode produk kosong. Lengkapi di formulir.');
});

test('daftar item dibatasi maksimum 20 baris', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['purchase_request.create'], $branch);

    $items = array_map(fn (int $i): array => ['product_query' => "BARANG-{$i}", 'quantity' => 1], range(1, 25));

    $data = draftInvoke('draft_purchase_request', $user, ['items' => $items]);

    expect(count($data['draft_action']['warnings']))->toBe(20);
});

test('produk hanya cocok LIKE parsial (printer -> Tinta Printer) tidak mengisi product_id dan menjaga jumlah di warning serta summary', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['purchase_request.create'], $branch);
    $tinta = draftProduct('OS-ATK-002', 'Tinta Printer Hitam 003', $branch);

    $data = draftInvoke('draft_purchase_request', $user, [
        'items' => [['product_query' => 'printer', 'quantity' => 5]],
    ]);

    expectCanonicalDraft($data, 'purchase_request', '/purchase-requests');

    $draft = $data['draft_action'];
    $productIds = array_column($draft['prefill']['items'], 'product_id');

    expect($productIds)->not->toContain($tinta->id)
        ->and($draft['prefill']['items'])->toBe([])
        ->and($draft['warnings'])->toContain('Item 1: produk "printer" tidak cocok persis; kandidat terdekat "OS-ATK-002 Tinta Printer Hitam 003". Pilih produk di formulir. Jumlah diminta: 5.')
        ->and(implode("\n", $draft['summary_lines']))->toContain('printer')
        ->and(implode("\n", $draft['summary_lines']))->toContain('5')
        ->and(implode("\n", $draft['summary_lines']))->toContain('belum dipilih');
});

test('produk dengan nama persis tetap ter-prefill meski ada produk lain yang mengandung kata yang sama', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['purchase_request.create'], $branch);
    $tinta = draftProduct('OS-ATK-002', 'Tinta Printer Hitam 003', $branch);
    draftProduct('OS-ATK-001', 'Printer Laser Mono', $branch);

    $data = draftInvoke('draft_purchase_request', $user, [
        'items' => [['product_query' => 'Tinta Printer Hitam 003', 'quantity' => 5]],
    ]);

    expect($data['draft_action']['prefill']['items'][0]['product_id'])->toBe($tinta->id)
        ->and($data['draft_action']['warnings'])->toBe([]);
});

test('departemen, pelanggan, dan kendaraan yang hanya cocok LIKE parsial tidak mengisi id di prefill', function () {
    $branch = Branch::factory()->create();
    $department = Department::factory()->create(['name' => 'Operasional Lapangan']);
    $customer = draftCustomer('CV Maju Jaya Sentosa', $branch);
    $asset = Asset::factory()->create(['branch_id' => $branch->id, 'name' => 'Toyota Avanza']);
    $unit = VehicleUnit::factory()->create(['asset_id' => $asset->id, 'plate_number' => 'B 4321 LPN', 'is_active' => true]);

    $prUser = draftUser(['purchase_request.create'], $branch);
    $prData = draftInvoke('draft_purchase_request', $prUser, ['department_query' => 'Operasional']);

    expect($prData['draft_action']['prefill']['department_id'])->toBeNull()
        ->and(implode("\n", $prData['draft_action']['warnings']))->toContain($department->name)
        ->and(implode("\n", $prData['draft_action']['warnings']))->toContain('tidak cocok persis');

    $soUser = draftUser(['sales_order.create'], $branch);
    $soData = draftInvoke('draft_sales_order', $soUser, ['customer_query' => 'Maju Jaya']);

    expect($soData['draft_action']['prefill']['customer_id'])->toBeNull()
        ->and(implode("\n", $soData['draft_action']['warnings']))->toContain($customer->name)
        ->and(implode("\n", $soData['draft_action']['warnings']))->toContain('tidak cocok persis');

    $loanUser = draftUser(['vehicle_loan.request'], $branch);
    $loanData = draftInvoke('draft_vehicle_loan', $loanUser, [
        'vehicle_query' => 'Avanza',
        'destination' => 'Bandung',
    ]);

    expectCanonicalDraft($loanData, 'vehicle_loan', '/vehicle-loans/request');

    expect($loanData['draft_action']['prefill']['vehicle_unit_id'])->toBeNull()
        ->and($loanData['draft_action']['prefill']['vehicle_unit_id'])->not->toBe($unit->id)
        ->and(implode("\n", $loanData['draft_action']['warnings']))->toContain('B 4321 LPN Toyota Avanza')
        ->and(implode("\n", $loanData['draft_action']['warnings']))->toContain('tidak cocok persis')
        ->and(implode("\n", $loanData['draft_action']['summary_lines']))->toContain('belum dipilih');
});

test('draft_vehicle_loan dengan argumen parsial tetap menghasilkan draft_action valid dengan warnings', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['vehicle_loan.request'], $branch);

    $data = draftInvoke('draft_vehicle_loan', $user, [
        'start_date' => 'besok',
        'purpose' => 'Perjalanan dinas ke luar kota',
        'destination' => 'Bandung',
    ]);

    expectCanonicalDraft($data, 'vehicle_loan', '/vehicle-loans/request');

    expect($data['draft_action']['warnings'])->not->toBeEmpty()
        ->and($data['draft_action']['prefill']['start_at'])->toBeNull()
        ->and($data['draft_action']['prefill']['vehicle_unit_id'])->toBeNull()
        ->and($data['draft_action']['prefill']['purpose'])->toBe('Perjalanan dinas ke luar kota');
});

test('keempat deskripsi draft tool menyatakan boleh dipanggil walau detail belum lengkap', function (string $tool) {
    $description = app(ToolRegistry::class)->get($tool)->description();

    expect($description)->toContain('even when some details are missing')
        ->and($description)->toContain('warnings');
})->with(DRAFT_TOOL_NAMES);

// ---------------------------------------------------------------------------
// 7. ContextualToolSelector: draft hanya bila niat membuat
// ---------------------------------------------------------------------------

/** @return list<array<string, mixed>> */
function draftAuthorizedDefinitions(): array
{
    return array_map(fn (string $name): array => [
        'type' => 'function',
        'function' => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object']],
    ], [
        'report_link', 'search_user_guide', 'my_pending_approvals', 'my_vehicle_loans',
        'stock_on_hand', 'ar_aging_summary', 'ap_aging_summary', 'asset_lookup',
        'purchase_order_status', 'customer_outstanding', 'supplier_outstanding',
        'sales_order_status', 'tax_compliance_summary', 'crm_pipeline_summary',
        ...DRAFT_TOOL_NAMES,
    ]);
}

/** @return list<string> */
function draftSelectedNames(string $question, ?string $pageContext = null): array
{
    $selected = (new ContextualToolSelector)->select(draftAuthorizedDefinitions(), $question, $pageContext);

    return array_column(array_column($selected, 'function'), 'name');
}

test('prompt buatkan draft permintaan pembelian memilih draft_purchase_request dan total <= 6', function () {
    $names = draftSelectedNames('buatkan draft permintaan pembelian kertas A4');

    expect($names)->toContain('draft_purchase_request')
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
});

test('prompt draft pinjaman kendaraan memilih draft_vehicle_loan', function () {
    expect(draftSelectedNames('ajukan pinjaman kendaraan besok'))->toContain('draft_vehicle_loan');
});

test('prompt draft penawaran dan pesanan penjualan memilih draft yang sesuai', function () {
    expect(draftSelectedNames('siapkan penawaran untuk pelanggan'))->toContain('draft_sales_quotation')
        ->and(draftSelectedNames('buat pesanan penjualan baru'))->toContain('draft_sales_order');
});

test('halaman formulir terkait disertai niat membuat memilih draft tool', function () {
    expect(draftSelectedNames('buat baru', '/purchase-requests'))->toContain('draft_purchase_request');
});

test('halaman /sales-quotations dan /sales-orders memilih draft yang sesuai bila ada niat membuat', function () {
    expect(draftSelectedNames('buat baru', '/sales-quotations'))->toContain('draft_sales_quotation')
        ->and(draftSelectedNames('buat baru', '/sales-orders'))->toContain('draft_sales_order');
});

test('prompt campuran banyak kata kunci read-only tetap memasukkan draft sebelum kuota habis', function () {
    $names = draftSelectedNames(
        'buatkan pesanan penjualan pelanggan Budi atas barang stok di gudang, cek piutang, faktur, aset, persetujuan, utang pemasok, dan stok lainnya',
    );

    expect($names)->toContain('draft_sales_order')
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
});

test('halaman terkait tanpa niat membuat tidak memilih draft tool', function () {
    expect(draftSelectedNames('ringkasan permintaan pembelian bulan ini', '/purchase-requests'))
        ->not->toContain('draft_purchase_request');
});

test('prompt read-only stok gudang tidak memasukkan draft tools dan tetap <= 6', function () {
    $names = draftSelectedNames('cek stok gudang');

    expect(array_intersect(DRAFT_TOOL_NAMES, $names))->toBe([])
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
});

test('prompt read-only ringkasan piutang tidak memasukkan draft tools', function () {
    $names = draftSelectedNames('ringkasan piutang');

    expect(array_intersect(DRAFT_TOOL_NAMES, $names))->toBe([])
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
});

test('pertanyaan tanpa kata niat tidak memilih draft meski ada kata domain', function () {
    expect(array_intersect(DRAFT_TOOL_NAMES, draftSelectedNames('berapa total kendaraan aktif')))->toBe([]);
});

test('tanpa keyword dan niat selector hanya memilih tool wajib tanpa filler maupun draft', function () {
    $names = draftSelectedNames('halo apa kabar');

    expect($names)->toBe(['search_user_guide', 'report_link'])
        ->and(array_intersect(DRAFT_TOOL_NAMES, $names))->toBe([]);
});

test('status order pembelian tidak memicu draft tool dan tetap memilih purchase_order_status', function () {
    $names = draftSelectedNames('Tolong cek status order pembelian PO-1');

    expect($names)->toContain('purchase_order_status')
        ->and(array_filter($names, fn (string $name): bool => str_starts_with($name, 'draft_')))->toBe([])
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
});

test('Buatkan draf permintaan pembelian untuk 10 kursi memilih draft_purchase_request', function () {
    $names = draftSelectedNames('Buatkan draf permintaan pembelian untuk 10 kursi');

    expect($names)->toContain('draft_purchase_request')
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
});

test('frasa status pesan dan pinjaman kendaraan tidak pernah memicu draft tool', function (string $question) {
    $names = draftSelectedNames($question);

    expect(array_filter($names, fn (string $name): bool => str_starts_with($name, 'draft_')))->toBe([]);
})->with([
    'status order pembelian' => ['status order pembelian'],
    'pesan yang baru masuk' => ['pesan yang baru masuk'],
    'pinjaman kendaraan saya' => ['pinjaman kendaraan saya'],
]);

// ---------------------------------------------------------------------------
// 8. Migrasi aditif: up/down aman dan idempoten
// ---------------------------------------------------------------------------

test('migrasi draft_actions dapat di-down lalu di-up kembali tanpa kehilangan kolom', function () {
    $migration = require database_path('migrations/2026_12_20_000060_add_draft_actions_to_assistant_messages_table.php');

    try {
        $migration->down();

        expect(Schema::hasColumn('assistant_messages', 'draft_actions'))->toBeFalse();
    } finally {
        if (! Schema::hasColumn('assistant_messages', 'draft_actions')) {
            $migration->up();
        }
    }

    expect(Schema::hasColumn('assistant_messages', 'draft_actions'))->toBeTrue();
});

test('AssistantMessage menyimpan dan membaca draft_actions sebagai array', function () {
    $user = draftUser([]);
    $message = draftTurn($user, 'uji kolom draft');

    $message->forceFill(['draft_actions' => [['type' => 'sales_order', 'title' => 'x', 'target_route' => '/sales-orders', 'prefill' => []]]])->save();

    expect($message->refresh()->draft_actions[0]['type'])->toBe('sales_order');
});

test('migrasi draft_actions aman di-up dua kali tanpa error (idempoten)', function () {
    $migration = require database_path('migrations/2026_12_20_000060_add_draft_actions_to_assistant_messages_table.php');

    // Kolom sudah ada dari migrasi utama: up() kedua harus no-op dan tidak melempar.
    $migration->up();
    $migration->up();

    expect(Schema::hasColumn('assistant_messages', 'draft_actions'))->toBeTrue();
});

// ---------------------------------------------------------------------------
// 9. Regresi audit #1010: tanggal tidak valid, notes non-string, cap, LIKE, cabang kendaraan
// ---------------------------------------------------------------------------

test('tanggal tidak valid (besok, 2027-02-30, ISO datetime) tidak crash dan menghasilkan warning', function (string $badDate) {
    $branch = Branch::factory()->create();
    $user = draftUser(['sales_order.create'], $branch);
    $customer = draftCustomer('Pelanggan Tanggal', $branch);

    $data = draftInvoke('draft_sales_order', $user, [
        'customer_query' => $customer->name,
        'delivery_date' => $badDate,
    ]);

    expect($data['draft_action']['prefill']['expected_delivery_date'])->toBeNull()
        ->and($data['draft_action']['warnings'])->not->toBeEmpty();
})->with(['besok', '2027-02-30', '2027-04-01T08:00:00']);

test('notes item non-string dan item non-array tidak memicu TypeError', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['purchase_request.create'], $branch);
    draftProduct('PRD-NOTE-001', 'Pulpen Gel', $branch);

    $data = draftInvoke('draft_purchase_request', $user, [
        'items' => [
            ['product_query' => 'PRD-NOTE-001', 'quantity' => 1, 'notes' => 123],
            'not-an-array',
        ],
    ]);

    expect($data['draft_action']['prefill']['items'])->toHaveCount(1)
        ->and($data['draft_action']['prefill']['items'][0]['notes'])->toBeNull();
});

test('cap MAX_DRAFT_ACTIONS: enam panggilan draft hanya menyimpan lima', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['sales_order.create', 'assistant.use'], $branch);
    draftCustomer('Pelanggan Cap', $branch);
    $message = draftTurn($user, 'buat pesanan penjualan');

    // Tiap pushToolCall = satu langkah; naikkan batas langkah agar 6 draft benar-benar dieksekusi.
    config(['assistant.max_tool_steps' => 10]);

    $llm = new FakeLlmClient;

    for ($i = 1; $i <= 6; $i++) {
        $llm->pushToolCall('draft_sales_order', ['customer_query' => 'Pelanggan Cap'], 'call_cap_' . $i);
    }

    $llm->pushResponse('Selesai.', 'stop');

    app()->instance(LlmClient::class, $llm);
    app(AssistantOrchestrator::class)->run($message, $user);

    $message->refresh();

    expect(AssistantOrchestrator::MAX_DRAFT_ACTIONS)->toBe(5)
        ->and($message->draft_actions)->toHaveCount(5);
});

test('wildcard LIKE (%, _, \\) di kueri pelanggan di-escape dan tidak mencocokkan semua baris', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['sales_order.create'], $branch);
    draftCustomer('Budi Santoso', $branch);
    draftCustomer('Siti Aminah', $branch);

    $data = draftInvoke('draft_sales_order', $user, ['customer_query' => '%']);
    expect($data['draft_action']['prefill']['customer_id'])->toBeNull();

    $data = draftInvoke('draft_sales_order', $user, ['customer_query' => '_']);
    expect($data['draft_action']['prefill']['customer_id'])->toBeNull();

    $data = draftInvoke('draft_sales_order', $user, ['customer_query' => '\\']);
    expect($data['draft_action']['prefill']['customer_id'])->toBeNull();
});

test('draft_vehicle_loan: user cabang A tidak menemukan kendaraan ber-Asset cabang B', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $user = draftUser(['vehicle_loan.request'], $branchA);
    $assetB = Asset::factory()->create(['branch_id' => $branchB->id, 'name' => 'Honda Brio']);
    VehicleUnit::factory()->create(['asset_id' => $assetB->id, 'plate_number' => 'D 7777 BRI', 'is_active' => true]);

    $data = draftInvoke('draft_vehicle_loan', $user, ['vehicle_query' => 'D 7777 BRI']);

    expect($data['draft_action']['prefill']['vehicle_unit_id'])->toBeNull()
        ->and($data['draft_action']['warnings'])->not->toBeEmpty();
});

test('draft_vehicle_loan: user view_all_branches menemukan kendaraan cabang mana pun', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $user = draftUser(['vehicle_loan.request', 'view_all_branches'], $branchA);
    $assetB = Asset::factory()->create(['branch_id' => $branchB->id, 'name' => 'Honda Brio']);
    $unitB = VehicleUnit::factory()->create(['asset_id' => $assetB->id, 'plate_number' => 'D 8888 BRI', 'is_active' => true]);

    $data = draftInvoke('draft_vehicle_loan', $user, ['vehicle_query' => 'D 8888 BRI']);

    expect($data['draft_action']['prefill']['vehicle_unit_id'])->toBe($unitB->id);
});

test('draft_vehicle_loan: plat persis diutamakan dan tidak menjadi ambigu oleh prefix', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['vehicle_loan.request'], $branch);
    // Satu Asset hanya boleh punya satu VehicleUnit (unique asset_id): pakai dua Asset.
    $assetExact = Asset::factory()->create(['branch_id' => $branch->id, 'name' => 'Toyota Innova']);
    $assetPrefix = Asset::factory()->create(['branch_id' => $branch->id, 'name' => 'Toyota Avanza']);
    $exact = VehicleUnit::factory()->create(['asset_id' => $assetExact->id, 'plate_number' => 'B 12 AB', 'is_active' => true]);
    VehicleUnit::factory()->create(['asset_id' => $assetPrefix->id, 'plate_number' => 'B 12 ABC', 'is_active' => true]);

    $data = draftInvoke('draft_vehicle_loan', $user, ['vehicle_query' => 'B 12 AB']);

    expect($data['draft_action']['prefill']['vehicle_unit_id'])->toBe($exact->id);
});

test('draft_vehicle_loan: tanggal selesai sebelum mulai menghasilkan warning', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['vehicle_loan.request'], $branch);

    $data = draftInvoke('draft_vehicle_loan', $user, [
        'start_date' => '2027-04-05',
        'end_date' => '2027-04-01',
        'purpose' => 'Uji rentang tanggal',
        'destination' => 'Bekasi',
        'notes' => 'Bawa STNK',
    ]);

    expect($data['draft_action']['warnings'])->toContain('Tanggal selesai harus setelah tanggal mulai. Periksa kembali di formulir.')
        ->and($data['draft_action']['prefill']['destination'])->toBe('Bekasi')
        ->and($data['draft_action']['prefill']['notes'])->toBe('Bawa STNK');
});

test('pemanggilan tool draft yang gagal (giliran failed) tidak meninggalkan event draft_action yatim', function () {
    $branch = Branch::factory()->create();
    $user = draftUser(['sales_order.create', 'assistant.use'], $branch);
    draftCustomer('Pelanggan Yatim', $branch);
    $message = draftTurn($user, 'buat pesanan penjualan');

    // Tool sukses (draft tersimpan di memori giliran) lalu provider gagal -> finishFailed.
    $llm = (new FakeLlmClient)
        ->pushToolCall('draft_sales_order', ['customer_query' => 'Pelanggan Yatim'], 'call_orphan')
        ->pushFailure('provider_unavailable', 'Simulasi gagal.');

    app()->instance(LlmClient::class, $llm);
    app(AssistantOrchestrator::class)->run($message, $user);

    $message->refresh();
    $events = app(AssistantTurnStreamBuffer::class)->since((string) $message->ulid);
    $draftEvents = array_values(array_filter($events, fn (array $event): bool => $event['type'] === 'draft_action'));

    expect($message->status)->toBe(AssistantMessage::STATUS_FAILED)
        ->and($message->draft_actions)->toBeNull()
        ->and($draftEvents)->toBeEmpty();
});

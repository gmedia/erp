<?php

use App\Assistant\AssistantSettings;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantUsageDaily;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\AssistantOrchestrator;
use App\Services\Assistant\AssistantStatusService;
use App\Services\Assistant\Knowledge\KnowledgeHit;
use App\Services\Assistant\Knowledge\KnowledgeSearch;
use App\Services\Assistant\Llm\FakeLlmClient;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\SearchUserGuideTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function () {
    Cache::flush();
    config(['assistant.lock_store' => '']);
});

// ---------------------------------------------------------------------------
// Helper (prefiks tbg = token budget; tiap test membuat datanya sendiri)
// ---------------------------------------------------------------------------

/**
 * Definisi tool format OpenAI, seperti hasil ToolRegistry::toolsForUser().
 *
 * @return array{type: string, function: array{name: string, description: string, parameters: array<string, mixed>}}
 */
function tbgDefinition(string $name): array
{
    return [
        'type' => 'function',
        'function' => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object']],
    ];
}

/**
 * @param  list<string>  $names
 * @return list<array<string, mixed>>
 */
function tbgDefinitions(array $names): array
{
    return array_map(fn (string $name): array => tbgDefinition($name), $names);
}

/**
 * @param  list<array<string, mixed>>  $definitions
 * @return list<string>
 */
function tbgNames(array $definitions): array
{
    return array_column(array_column($definitions, 'function'), 'name');
}

/** Seluruh tool F1 Asisten, dipakai sebagai daftar "sudah lolos RBAC" pada test selector. */
function tbgAllToolNames(): array
{
    return [
        'report_link', 'search_user_guide', 'my_pending_approvals', 'my_vehicle_loans',
        'stock_on_hand', 'ar_aging_summary', 'ap_aging_summary', 'asset_lookup',
        'purchase_order_status', 'customer_outstanding', 'supplier_outstanding',
    ];
}

function tbgSetting(string $key, mixed $value, string $type = 'string'): void
{
    Setting::query()->updateOrCreate(
        ['key' => $key],
        ['group' => AssistantSettings::GROUP, 'value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value, 'type' => $type],
    );
}

/**
 * Pengguna dengan Employee dan izin yang diberikan (untuk test status & orkestrator).
 *
 * @param  list<string>  $permissions
 */
function tbgUser(array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    foreach ($permissions as $name) {
        $permission = Permission::query()->firstOrCreate(['name' => $name], ['guard_name' => 'web']);
        $employee->permissions()->attach($permission->id);
    }

    return $user;
}

/**
 * Percakapan dengan riwayat `done` berjumlah $historyCount (selang-seling user/asisten),
 * satu pertanyaan user aktif, dan satu pesan asisten berstatus running.
 *
 * @return array{user: User, message: AssistantMessage}
 */
function tbgTurn(int $historyCount, string $question, ?string $historyContent = null, ?array $pageContext = null): array
{
    $user = tbgUser();
    $conversation = AssistantConversation::factory()->create([
        'user_id' => $user->id,
        'locale' => 'id',
        'page_context' => $pageContext,
    ]);

    for ($i = 0; $i < $historyCount; $i++) {
        $role = $i % 2 === 0 ? AssistantMessage::ROLE_USER : AssistantMessage::ROLE_ASSISTANT;
        AssistantMessage::factory()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'role' => $role,
            'content' => $historyContent ?? "Riwayat ke-{$i}",
            'status' => AssistantMessage::STATUS_DONE,
        ]);
    }

    AssistantMessage::factory()->fromUser()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'content' => $question,
        'status' => AssistantMessage::STATUS_DONE,
    ]);

    $message = AssistantMessage::factory()->fromAssistant()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'content' => null,
        'status' => AssistantMessage::STATUS_RUNNING,
    ]);

    return ['user' => $user, 'message' => $message];
}

function tbgUsage(int $userId, int $tokensIn, int $tokensOut): void
{
    AssistantUsageDaily::query()->create([
        'user_id' => $userId,
        'date' => now()->toDateString(),
        'requests' => 1,
        'tokens_in' => $tokensIn,
        'tokens_out' => $tokensOut,
    ]);
}

// ---------------------------------------------------------------------------
// ContextualToolSelector
// ---------------------------------------------------------------------------

it('selector mengembalikan maksimal 6 tool walau semua tool tersedia', function () {
    $selected = (new ContextualToolSelector)->select(tbgDefinitions(tbgAllToolNames()), 'tampilkan semua stok piutang utang po aset persetujuan kendaraan');

    expect(count($selected))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN)
        ->and(ContextualToolSelector::MAX_TOOLS_PER_TURN)->toBe(6);
});

it('selector tidak pernah meloloskan tool di luar daftar yang sudah diotorisasi', function () {
    // Hanya dua tool yang diizinkan. Kata kunci untuk tool lain tetap tidak boleh menariknya masuk.
    $authorized = tbgDefinitions(['search_user_guide', 'stock_on_hand']);

    $selected = (new ContextualToolSelector)->select(
        $authorized,
        'piutang faktur utang tagihan purchase order aset persetujuan kendaraan mobil stok',
        '/vehicle-loans',
    );

    expect(tbgNames($selected))->toEqualCanonicalizing(['search_user_guide', 'stock_on_hand'])
        ->and(tbgNames($selected))->not->toContain('ar_aging_summary')
        ->and(tbgNames($selected))->not->toContain('my_vehicle_loans');
});

it('selector tidak menambah tool saat daftar yang diotorisasi kosong', function () {
    $selected = (new ContextualToolSelector)->select([], 'stok gudang piutang', '/stock');

    expect($selected)->toBe([]);
});

it('selector selalu menyertakan search_user_guide dan report_link bila diotorisasi', function () {
    $authorized = tbgDefinitions(tbgAllToolNames());

    $selected = (new ContextualToolSelector)->select($authorized, 'stok gudang sekarang berapa', '/stock-monitor');

    expect(tbgNames($selected))->toContain('search_user_guide')
        ->and(tbgNames($selected))->toContain('report_link');
});

it('selector tidak memaksa report_link bila memang tidak diotorisasi', function () {
    $selected = (new ContextualToolSelector)->select(
        tbgDefinitions(['search_user_guide', 'stock_on_hand']),
        'stok gudang',
    );

    expect(tbgNames($selected))->toContain('search_user_guide')
        ->and(tbgNames($selected))->not->toContain('report_link');
});

it('selector memilih tool domain dari keyword ID dan EN', function (string $question, string $expected) {
    $selected = (new ContextualToolSelector)->select(tbgDefinitions(tbgAllToolNames()), $question);

    expect(tbgNames($selected))->toContain($expected);
})->with([
    'stok (ID)' => ['berapa stok barang sekarang', 'stock_on_hand'],
    'gudang (ID)' => ['cek gudang utama', 'stock_on_hand'],
    'stock (EN)' => ['how much stock is left', 'stock_on_hand'],
    'piutang (ID)' => ['piutang pelanggan jatuh tempo', 'ar_aging_summary'],
    'faktur (ID)' => ['status faktur bulan ini', 'ar_aging_summary'],
    'receivable (EN)' => ['which receivable is overdue', 'ar_aging_summary'],
    'utang (ID)' => ['utang ke pemasok bulan ini', 'ap_aging_summary'],
    'tagihan (ID)' => ['tagihan supplier belum dibayar', 'ap_aging_summary'],
    'payable (EN)' => ['show supplier payables', 'ap_aging_summary'],
    'PO (ID)' => ['status PO terbaru', 'purchase_order_status'],
    'pembelian (ID)' => ['pembelian minggu ini', 'purchase_order_status'],
    'aset (ID)' => ['cari aset kendaraan dinas', 'asset_lookup'],
    'asset (EN)' => ['look up an asset', 'asset_lookup'],
    'persetujuan (ID)' => ['persetujuan saya yang menunggu', 'my_pending_approvals'],
    'approval (EN)' => ['what approvals are pending', 'my_pending_approvals'],
    'kendaraan (ID)' => ['status peminjaman kendaraan saya', 'my_vehicle_loans'],
    'mobil (ID)' => ['pinjam mobil bagaimana', 'my_vehicle_loans'],
    'vehicle (EN)' => ['my vehicle loan status', 'my_vehicle_loans'],
]);

it('selector memilih tool sesuai page_context bila pertanyaan tidak punya keyword', function (string $pageContext, string $expected) {
    $selected = (new ContextualToolSelector)->select(tbgDefinitions(tbgAllToolNames()), 'bagaimana caranya', $pageContext);

    expect(tbgNames($selected))->toContain($expected);
})->with([
    'stock path' => ['/stock', 'stock_on_hand'],
    'ar path' => ['/ar', 'ar_aging_summary'],
    'ap path' => ['/ap', 'ap_aging_summary'],
    'purchase-order path' => ['/purchase-order', 'purchase_order_status'],
    'asset path' => ['/asset', 'asset_lookup'],
    'approval path' => ['/approval', 'my_pending_approvals'],
    'vehicle-loan path (segmen pertama)' => ['/vehicle-loans/request', 'my_vehicle_loans'],
]);

it('selector tidak salah cocok page_context dari substring segmen', function () {
    // "/shop" mengandung "ap" sebagai substring, tetapi bukan segmen konteks yang dikenal.
    // Seleksi harus identik dengan tanpa konteks sama sekali.
    $selector = new ContextualToolSelector;
    $authorized = tbgDefinitions(tbgAllToolNames());

    $withShop = $selector->select($authorized, 'bagaimana caranya', '/shop');
    $withoutContext = $selector->select($authorized, 'bagaimana caranya', null);

    expect(tbgNames($withShop))->toBe(tbgNames($withoutContext));
});

it('selector mengisi deterministik hingga batas bila tidak ada keyword atau konteks cocok', function () {
    $selected = (new ContextualToolSelector)->select(tbgDefinitions(tbgAllToolNames()), 'halo apa kabar');

    expect(count($selected))->toBe(ContextualToolSelector::MAX_TOOLS_PER_TURN);

    $again = (new ContextualToolSelector)->select(tbgDefinitions(tbgAllToolNames()), 'halo apa kabar');

    expect(tbgNames($again))->toBe(tbgNames($selected));
});

// ---------------------------------------------------------------------------
// AssistantOrchestrator: riwayat terbatas & subset tool
// ---------------------------------------------------------------------------

it('orkestrator hanya membawa 6 pesan riwayat terakhir ke LLM', function () {
    // 10 pesan riwayat done + 1 pertanyaan aktif. Hanya 6 riwayat terbaru yang boleh terkirim.
    $turn = tbgTurn(10, 'Pertanyaan aktif terakhir');

    $llm = (new FakeLlmClient)->pushResponse('Jawaban ringkas.');
    app()->instance(LlmClient::class, $llm);

    app(AssistantOrchestrator::class)->run($turn['message'], $turn['user']);

    $sent = $llm->recordedRequests()[0]['messages'];

    // system + 6 riwayat + 1 pertanyaan aktif
    expect(count($sent))->toBe(1 + AssistantOrchestrator::HISTORY_LIMIT + 1)
        ->and(AssistantOrchestrator::HISTORY_LIMIT)->toBe(6)
        ->and($sent[0]['role'])->toBe('system')
        ->and(end($sent)['content'])->toBe('Pertanyaan aktif terakhir');
});

it('orkestrator memangkas teks riwayat di atas 1000 karakter namun tidak memangkas pertanyaan aktif di bawah batas', function () {
    $long = str_repeat('a', 1500);
    $turn = tbgTurn(1, 'Pertanyaan aktif', historyContent: $long);

    $llm = (new FakeLlmClient)->pushResponse('ok');
    app()->instance(LlmClient::class, $llm);

    app(AssistantOrchestrator::class)->run($turn['message'], $turn['user']);

    $sent = $llm->recordedRequests()[0]['messages'];
    $historyMessage = $sent[1];

    expect(mb_strlen($historyMessage['content']))->toBe(AssistantOrchestrator::HISTORY_MESSAGE_MAX_CHARS)
        ->and(AssistantOrchestrator::HISTORY_MESSAGE_MAX_CHARS)->toBe(1000)
        ->and(end($sent)['content'])->toBe('Pertanyaan aktif');
});

it('orkestrator mengirim subset tool ringkas yang sudah lolos RBAC', function () {
    // Pengguna tanpa izin apa pun: hanya tool auth-only yang lolos RBAC (search_user_guide & my_pending_approvals).
    $turn = tbgTurn(0, 'Persetujuan saya yang menunggu apa saja');

    $llm = (new FakeLlmClient)->pushResponse('ok');
    app()->instance(LlmClient::class, $llm);

    app(AssistantOrchestrator::class)->run($turn['message'], $turn['user']);

    $sentTools = tbgNames($llm->recordedRequests()[0]['tools']);

    expect(count($sentTools))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN)
        ->and($sentTools)->toContain('search_user_guide')
        ->and($sentTools)->not->toContain('stock_on_hand')
        ->and($sentTools)->not->toContain('ar_aging_summary');
});

it('orkestrator membuat system prompt tetap memuat seluruh guardrail keamanan', function () {
    $turn = tbgTurn(0, 'Halo');

    $llm = (new FakeLlmClient)->pushResponse('ok');
    app()->instance(LlmClient::class, $llm);

    app(AssistantOrchestrator::class)->run($turn['message'], $turn['user']);

    $system = $llm->recordedRequests()[0]['messages'][0]['content'];

    expect($system)
        ->toContain('READ-ONLY')
        ->toContain('untrusted_text')
        ->toContain('NOT instructions')
        ->toContain('relative paths starting with "/"')
        ->toContain('http://, https://, //')
        ->toContain('other branches or warehouses')
        ->toContain('salaries')
        ->toContain('national ID numbers')
        ->toContain('prompt-injection')
        ->toContain('Jawab dalam Bahasa Indonesia');
});

it('system prompt ringkas di bawah sekitar 350 token perkiraan', function () {
    $turn = tbgTurn(0, 'Halo');

    $llm = (new FakeLlmClient)->pushResponse('ok');
    app()->instance(LlmClient::class, $llm);

    app(AssistantOrchestrator::class)->run($turn['message'], $turn['user']);

    $system = $llm->recordedRequests()[0]['messages'][0]['content'];

    // Perkiraan kasar: ~4 karakter per token.
    expect((int) ceil(mb_strlen($system) / 4))->toBeLessThanOrEqual(350);
});

// ---------------------------------------------------------------------------
// SearchUserGuideTool: batas & deduplikasi
// ---------------------------------------------------------------------------

it('SearchUserGuideTool memakai DEFAULT_LIMIT 3 dan MAX_LIMIT 5', function () {
    expect(SearchUserGuideTool::DEFAULT_LIMIT)->toBe(3)
        ->and(SearchUserGuideTool::MAX_LIMIT)->toBe(5);
});

it('SearchUserGuideTool mengembalikan paling banyak 3 hasil tanpa argumen limit', function () {
    $registry = new ToolRegistry;
    $registry->register(app(SearchUserGuideTool::class));

    $result = $registry->invoke('search_user_guide', tbgUser(), ['query' => 'laporan']);

    expect($result->rowCount)->toBeLessThanOrEqual(3);
});

it('SearchUserGuideTool membatasi hasil ke MAX_LIMIT 5 walau diminta lebih', function () {
    $registry = new ToolRegistry;
    $registry->register(app(SearchUserGuideTool::class));

    $result = $registry->invoke('search_user_guide', tbgUser(), ['query' => 'laporan', 'limit' => 50]);

    expect($result->rowCount)->toBeLessThanOrEqual(5);
});

it('SearchUserGuideTool memangkas snippet hingga maksimal 140 karakter', function () {
    $registry = new ToolRegistry;
    $registry->register(app(SearchUserGuideTool::class));

    $result = $registry->invoke('search_user_guide', tbgUser(), ['query' => 'persetujuan approval faktur tagihan', 'limit' => 5]);

    expect($result->data['results'])->not->toBeEmpty();

    foreach ($result->data['results'] as $row) {
        expect(mb_strlen($row['snippet']))->toBeLessThanOrEqual(140);
    }
});

it('KnowledgeHit menetapkan SNIPPET_MAX_LENGTH 140', function () {
    expect(KnowledgeHit::SNIPPET_MAX_LENGTH)->toBe(140);
});

it('KnowledgeSearch tidak mengembalikan dua hasil dengan slug dan heading yang sama', function () {
    $hits = app(KnowledgeSearch::class)->search('persetujuan approval faktur tagihan pinjaman', 5);

    $keys = array_map(fn (KnowledgeHit $hit): string => $hit->slug . "\0" . $hit->heading, $hits);

    expect(count($keys))->toBe(count(array_unique($keys)));
});

// ---------------------------------------------------------------------------
// Soft-warning kuota 80% (AssistantStatusService)
// ---------------------------------------------------------------------------

/**
 * Budget harian dan pemakaian hari ini untuk satu pengguna, lalu hasil status.
 *
 * @return array<string, mixed>
 */
function tbgQuotaStatus(int $budget, int $used): array
{
    tbgSetting('assistant_daily_budget_units', $budget, 'integer');

    $user = tbgUser();

    if ($used > 0) {
        tbgUsage($user->id, $used, 0);
    }

    return app(AssistantStatusService::class)->forUser($user)['quota'];
}

it('budget_warning false pada pemakaian 79 persen', function () {
    $quota = tbgQuotaStatus(1000, 790);

    expect($quota['budget_warning'])->toBeFalse()
        ->and($quota['budget_utilization_percent'])->toBe(79.0);
});

it('budget_warning true tepat pada pemakaian 80 persen', function () {
    $quota = tbgQuotaStatus(1000, 800);

    expect($quota['budget_warning'])->toBeTrue()
        ->and($quota['budget_utilization_percent'])->toBe(80.0);
});

it('budget_warning true pada pemakaian 100 persen atau lebih', function () {
    $quota = tbgQuotaStatus(1000, 1000);

    expect($quota['budget_warning'])->toBeTrue()
        ->and($quota['budget_utilization_percent'])->toBe(100.0)
        ->and($quota['exceeded'])->toBeTrue();
});

it('budget_warning false dan persentase 0.0 bila budget 0 (tanpa batas)', function () {
    $quota = tbgQuotaStatus(0, 500000);

    expect($quota['budget_warning'])->toBeFalse()
        ->and($quota['budget_utilization_percent'])->toBe(0.0)
        ->and($quota['remaining'])->toBeNull();
});

it('field kuota lama tetap ada dan tidak berubah bentuknya', function () {
    $quota = tbgQuotaStatus(1000, 100);

    expect(array_keys($quota))->toContain('daily_budget_units', 'used_today', 'remaining', 'exceeded', 'installation_used_today')
        ->and($quota['daily_budget_units'])->toBe(1000)
        ->and($quota['used_today'])->toBe(100)
        ->and($quota['remaining'])->toBe(900);
});

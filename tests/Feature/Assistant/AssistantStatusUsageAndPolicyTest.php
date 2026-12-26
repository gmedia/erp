<?php

use App\Assistant\AssistantSettings;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantToolCall;
use App\Models\AssistantUsageDaily;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Policies\AssistantConversationPolicy;
use App\Services\Assistant\AssistantAdminUsageService;
use App\Services\Assistant\AssistantStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Simpan satu setting Asisten. Tidak memakai seeder agar setiap test mandiri.
 */
function assistantSetting(string $key, mixed $value, string $type = 'string'): void
{
    Setting::query()->updateOrCreate(
        ['key' => $key],
        ['group' => AssistantSettings::GROUP, 'value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value, 'type' => $type],
    );
}

/**
 * Buat user dengan Employee dan izin yang diberikan.
 *
 * @param  list<string>  $permissions
 */
function assistantUserWithPermissions(array $permissions = []): User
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
 * @return list<string>
 */
function assistantPromptKeys(array $status): array
{
    return array_column($status['suggested_prompts'], 'key');
}

// ---------------------------------------------------------------------------
// AssistantConversationPolicy
// ---------------------------------------------------------------------------

test('policy: pemilik percakapan boleh view, delete, dan post message', function () {
    $owner = User::factory()->create();
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    $policy = new AssistantConversationPolicy;

    expect($policy->view($owner, $conversation))->toBeTrue()
        ->and($policy->delete($owner, $conversation))->toBeTrue()
        ->and($policy->postMessage($owner, $conversation))->toBeTrue();
});

test('policy: pemilik pesan boleh accessMessage', function () {
    $owner = User::factory()->create();
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    $message = AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $owner->id,
    ]);

    expect((new AssistantConversationPolicy)->accessMessage($owner, $message))->toBeTrue();
});

test('policy: user lain ditolak untuk view, delete, post, dan accessMessage', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    $message = AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $owner->id,
    ]);
    $policy = new AssistantConversationPolicy;

    expect($policy->view($other, $conversation))->toBeFalse()
        ->and($policy->delete($other, $conversation))->toBeFalse()
        ->and($policy->postMessage($other, $conversation))->toBeFalse()
        ->and($policy->accessMessage($other, $message))->toBeFalse();
});

test('policy: admin assistant.admin tetap ditolak membaca isi percakapan user lain', function () {
    $owner = User::factory()->create();
    $admin = assistantUserWithPermissions(['assistant.admin']);
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    $message = AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $owner->id,
    ]);
    $policy = new AssistantConversationPolicy;

    expect($admin->employee->hasPermission('assistant.admin'))->toBeTrue()
        ->and($policy->view($admin, $conversation))->toBeFalse()
        ->and($policy->delete($admin, $conversation))->toBeFalse()
        ->and($policy->postMessage($admin, $conversation))->toBeFalse()
        ->and($policy->accessMessage($admin, $message))->toBeFalse();
});

// ---------------------------------------------------------------------------
// AssistantStatusService
// ---------------------------------------------------------------------------

test('status: saran stok hanya untuk user dengan stock_monitor', function () {
    $withoutStock = assistantUserWithPermissions(['vehicle_loan']);
    $withStock = assistantUserWithPermissions(['vehicle_loan', 'stock_monitor']);
    $service = app(AssistantStatusService::class);

    $keysWithout = assistantPromptKeys($service->forUser($withoutStock));
    $keysWith = assistantPromptKeys($service->forUser($withStock));

    expect($keysWithout)->toContain('my_vehicle_loans')
        ->and($keysWithout)->not->toContain('stock_on_hand')
        ->and($keysWith)->toContain('my_vehicle_loans', 'stock_on_hand');
});

test('status: panduan dan persetujuan selalu ada, modul lain tidak tanpa izin', function () {
    $user = assistantUserWithPermissions();
    $keys = assistantPromptKeys(app(AssistantStatusService::class)->forUser($user));

    expect($keys)->toContain('guide', 'my_approvals')
        ->and($keys)->not->toContain('my_vehicle_loans', 'stock_on_hand', 'aging_summary', 'asset_guide', 'purchase_order_status', 'ar_due', 'ap_due');
});

test('status: user tanpa Employee hanya mendapat saran auth-only', function () {
    $user = User::factory()->create();
    $keys = assistantPromptKeys(app(AssistantStatusService::class)->forUser($user));

    expect($keys)->toBe(['guide', 'my_approvals']);
});

test('status: saran piutang dan utang mengikuti izin laporan masing-masing', function () {
    $ar = assistantUserWithPermissions(['ar_outstanding_report']);
    $ap = assistantUserWithPermissions(['ap_outstanding_report']);
    $service = app(AssistantStatusService::class);

    $arKeys = assistantPromptKeys($service->forUser($ar));
    $apKeys = assistantPromptKeys($service->forUser($ap));

    expect($arKeys)->toContain('ar_due')
        ->and($arKeys)->not->toContain('ap_due')
        ->and($apKeys)->toContain('ap_due')
        ->and($apKeys)->not->toContain('ar_due');
});

test('status: saran dibatasi maksimal 6 item', function () {
    $user = assistantUserWithPermissions([
        'vehicle_loan', 'stock_monitor', 'aging_dashboard', 'asset',
        'purchase_order', 'ar_outstanding_report', 'ap_outstanding_report',
    ]);

    $prompts = app(AssistantStatusService::class)->forUser($user)['suggested_prompts'];

    expect($prompts)->toHaveCount(AssistantStatusService::MAX_SUGGESTED_PROMPTS)
        ->and($prompts[0])->toHaveKeys(['key', 'category', 'label']);
});

test('status: locale en memakai label bahasa Inggris', function () {
    $user = assistantUserWithPermissions();
    $prompts = app(AssistantStatusService::class)->forUser($user, 'en')['suggested_prompts'];

    expect($prompts[0]['label'])->toBe('How do I use this ERP?');
});

test('status: mode, enabled, supports_tools, dan quota akurat', function () {
    assistantSetting('assistant_enabled', true, 'boolean');
    assistantSetting('assistant_mode', AssistantSettings::MODE_GUIDE_ONLY);
    assistantSetting('assistant_supports_tools', false, 'boolean');
    assistantSetting('assistant_daily_budget_units', 1000, 'integer');

    $user = assistantUserWithPermissions();
    $other = User::factory()->create();

    AssistantUsageDaily::query()->create([
        'user_id' => $user->id, 'date' => now()->toDateString(),
        'requests' => 2, 'tokens_in' => 300, 'tokens_out' => 200,
    ]);
    AssistantUsageDaily::query()->create([
        'user_id' => $other->id, 'date' => now()->toDateString(),
        'requests' => 1, 'tokens_in' => 50, 'tokens_out' => 50,
    ]);

    $status = app(AssistantStatusService::class)->forUser($user);

    expect($status['enabled'])->toBeTrue()
        ->and($status['mode'])->toBe(AssistantSettings::MODE_GUIDE_ONLY)
        ->and($status['supports_tools'])->toBeFalse()
        ->and($status['quota'])->toMatchArray([
            'daily_budget_units' => 1000,
            'used_today' => 500,
            'remaining' => 500,
            'exceeded' => false,
            'installation_used_today' => 600,
        ]);
});

test('status: mode tidak dikenal dikembalikan sebagai off dan kuota terlampaui ditandai', function () {
    assistantSetting('assistant_mode', 'tidak-dikenal');
    assistantSetting('assistant_daily_budget_units', 100, 'integer');

    $user = assistantUserWithPermissions();
    AssistantUsageDaily::query()->create([
        'user_id' => $user->id, 'date' => now()->toDateString(),
        'requests' => 1, 'tokens_in' => 80, 'tokens_out' => 40,
    ]);

    $status = app(AssistantStatusService::class)->forUser($user);

    expect($status['mode'])->toBe(AssistantSettings::MODE_OFF)
        ->and($status['quota']['exceeded'])->toBeTrue()
        ->and($status['quota']['remaining'])->toBe(0);
});

test('status: budget 0 berarti tanpa batas (remaining null)', function () {
    assistantSetting('assistant_daily_budget_units', 0, 'integer');

    $status = app(AssistantStatusService::class)->forUser(assistantUserWithPermissions());

    expect($status['quota']['remaining'])->toBeNull()
        ->and($status['quota']['exceeded'])->toBeFalse();
});

test('status: aman saat Auth::user() null dan tidak memanggil Auth', function () {
    Auth::logout();
    $user = assistantUserWithPermissions(['stock_monitor']);

    expect(Auth::user())->toBeNull();

    $status = app(AssistantStatusService::class)->forUser($user);

    expect($status)->toHaveKeys(['enabled', 'mode', 'supports_tools', 'quota', 'suggested_prompts', 'queued_overdue_count'])
        ->and(assistantPromptKeys($status))->toContain('stock_on_hand')
        ->and(Auth::user())->toBeNull();
});

// ---------------------------------------------------------------------------
// AssistantAdminUsageService
// ---------------------------------------------------------------------------

test('admin usage: agregasi harian dan total dalam rentang hari', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $today = now()->startOfDay();

    AssistantUsageDaily::query()->create([
        'user_id' => $userA->id, 'date' => $today->toDateString(),
        'requests' => 3, 'tokens_in' => 100, 'tokens_out' => 50,
    ]);
    AssistantUsageDaily::query()->create([
        'user_id' => $userB->id, 'date' => $today->toDateString(),
        'requests' => 1, 'tokens_in' => 10, 'tokens_out' => 5,
    ]);
    AssistantUsageDaily::query()->create([
        'user_id' => $userA->id, 'date' => $today->copy()->subDays(10)->toDateString(),
        'requests' => 9, 'tokens_in' => 999, 'tokens_out' => 999,
    ]);

    $summary = app(AssistantAdminUsageService::class)->summary(7);

    expect($summary['range']['days'])->toBe(7)
        ->and($summary['daily'])->toHaveCount(7)
        ->and($summary['totals'])->toMatchArray([
            'requests' => 4,
            'tokens_in' => 110,
            'tokens_out' => 55,
            'active_users' => 2,
            'estimated_cost' => null,
        ]);

    $todayRow = collect($summary['daily'])->firstWhere('date', $today->toDateString());
    expect($todayRow)->toMatchArray([
        'requests' => 4, 'tokens_in' => 110, 'tokens_out' => 55, 'estimated_cost' => null,
    ]);
});

test('admin usage: days di-clamp ke rentang 1..90', function () {
    $service = app(AssistantAdminUsageService::class);

    expect($service->summary(0)['range']['days'])->toBe(1)
        ->and($service->summary(500)['range']['days'])->toBe(90)
        ->and($service->summary(500)['daily'])->toHaveCount(90);
});

test('admin usage: statistik tool per status dan rata-rata durasi', function () {
    $user = User::factory()->create();
    $conversation = AssistantConversation::factory()->create(['user_id' => $user->id]);
    $message = AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
    ]);

    foreach ([
        ['status' => 'ok', 'duration_ms' => 100],
        ['status' => 'ok', 'duration_ms' => 200],
        ['status' => 'denied', 'duration_ms' => null],
        ['status' => 'error', 'duration_ms' => 300],
    ] as $row) {
        AssistantToolCall::query()->create([
            'message_id' => $message->id,
            'tool' => 'stock_on_hand',
            'arguments' => ['rahasia' => 'JANGAN-TAMPIL'],
            'status' => $row['status'],
            'duration_ms' => $row['duration_ms'],
        ]);
    }

    $tools = app(AssistantAdminUsageService::class)->summary(30)['tools'];

    expect($tools)->toHaveCount(1)
        ->and($tools[0])->toMatchArray([
            'tool' => 'stock_on_hand',
            'total' => 4,
            'ok' => 2,
            'denied' => 1,
            'error' => 1,
            'avg_duration_ms' => 200,
        ]);
});

test('admin usage: estimated_cost null saat harga kosong', function () {
    assistantSetting('assistant_price_input_per_million', '');
    assistantSetting('assistant_price_output_per_million', '');

    $user = User::factory()->create();
    AssistantUsageDaily::query()->create([
        'user_id' => $user->id, 'date' => now()->toDateString(),
        'requests' => 1, 'tokens_in' => 1_000_000, 'tokens_out' => 1_000_000,
    ]);

    $summary = app(AssistantAdminUsageService::class)->summary(7);

    expect($summary['totals']['estimated_cost'])->toBeNull()
        ->and($summary['pricing'])->toBe(['input_per_million' => null, 'output_per_million' => null]);
});

test('admin usage: estimated_cost dihitung tepat saat harga terisi', function () {
    assistantSetting('assistant_price_input_per_million', '2.5');
    assistantSetting('assistant_price_output_per_million', '10');

    $user = User::factory()->create();
    AssistantUsageDaily::query()->create([
        'user_id' => $user->id, 'date' => now()->toDateString(),
        'requests' => 1, 'tokens_in' => 400_000, 'tokens_out' => 200_000,
    ]);

    $summary = app(AssistantAdminUsageService::class)->summary(7);

    // 2.5 * 0.4 + 10 * 0.2 = 1.0 + 2.0 = 3.0
    expect($summary['totals']['estimated_cost'])->toBe(3.0)
        ->and($summary['daily'][array_key_last($summary['daily'])]['estimated_cost'])->toBe(3.0)
        ->and($summary['pricing'])->toBe(['input_per_million' => 2.5, 'output_per_million' => 10.0]);
});

test('admin usage: harga non-numerik atau nol dianggap tidak ada', function () {
    assistantSetting('assistant_price_input_per_million', 'abc');
    assistantSetting('assistant_price_output_per_million', '0');

    $summary = app(AssistantAdminUsageService::class)->summary(7);

    expect($summary['totals']['estimated_cost'])->toBeNull()
        ->and($summary['pricing'])->toBe(['input_per_million' => null, 'output_per_million' => null]);
});

test('admin usage: payload tidak memuat teks percakapan, pesan, atau komentar', function () {
    $user = User::factory()->create();
    $conversation = AssistantConversation::factory()->create([
        'user_id' => $user->id,
        'title' => 'JUDUL-RAHASIA-PERCAKAPAN',
    ]);
    $message = AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'content' => 'ISI-PESAN-RAHASIA',
    ]);
    AssistantToolCall::query()->create([
        'message_id' => $message->id,
        'tool' => 'stock_on_hand',
        'arguments' => ['q' => 'ARGUMEN-RAHASIA'],
        'status' => 'ok',
        'duration_ms' => 10,
    ]);
    AssistantUsageDaily::query()->create([
        'user_id' => $user->id, 'date' => now()->toDateString(),
        'requests' => 1, 'tokens_in' => 1, 'tokens_out' => 1,
    ]);

    $json = json_encode(app(AssistantAdminUsageService::class)->summary(7), JSON_THROW_ON_ERROR);

    expect($json)->not->toContain('JUDUL-RAHASIA-PERCAKAPAN')
        ->and($json)->not->toContain('ISI-PESAN-RAHASIA')
        ->and($json)->not->toContain('ARGUMEN-RAHASIA')
        ->and($json)->not->toContain('"content"')
        ->and($json)->not->toContain('"title"')
        ->and($json)->not->toContain('"comment"');
});

test('admin usage: rentang kosong menghasilkan nol tanpa error', function () {
    $summary = app(AssistantAdminUsageService::class)->summary(3);

    expect($summary['totals'])->toMatchArray([
        'requests' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'active_users' => 0, 'estimated_cost' => null,
    ])
        ->and($summary['tools'])->toBe([])
        ->and($summary['daily'])->toHaveCount(3);
});

test('status: queued_overdue_count null untuk non-admin dan menghitung antrean > 60 detik untuk assistant.admin', function () {
    Auth::logout();
    $admin = assistantUserWithPermissions(['assistant.use', 'assistant.admin']);
    $regular = assistantUserWithPermissions(['assistant.use']);
    $service = app(AssistantStatusService::class);

    $owner = User::factory()->create();
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);

    $overdueQueued = AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $owner->id,
        'role' => AssistantMessage::ROLE_ASSISTANT,
        'status' => AssistantMessage::STATUS_QUEUED,
    ]);
    AssistantMessage::query()->whereKey($overdueQueued->getKey())->update(['created_at' => now()->subSeconds(120)]);

    $freshQueued = AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $owner->id,
        'role' => AssistantMessage::ROLE_ASSISTANT,
        'status' => AssistantMessage::STATUS_QUEUED,
    ]);
    AssistantMessage::query()->whereKey($freshQueued->getKey())->update(['created_at' => now()->subSeconds(10)]);

    $running = AssistantMessage::factory()->fromAssistant()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $owner->id,
        'status' => AssistantMessage::STATUS_RUNNING,
    ]);
    AssistantMessage::query()->whereKey($running->getKey())->update(['created_at' => now()->subSeconds(300)]);

    expect($service->forUser($regular)['queued_overdue_count'])->toBeNull()
        ->and(Auth::user())->toBeNull();

    expect($service->forUser($admin)['queued_overdue_count'])->toBe(1);
});

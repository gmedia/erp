<?php

use App\Assistant\AssistantSettings;
use App\Models\Permission;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class)->group('admin-settings');

/**
 * Jalankan migrasi grup assistant tanpa seeder. Setiap test membersihkan grup dulu
 * agar mandiri dan tidak bergantung pada urutan atau data test lain.
 */
function runAssistantSettingsMigration(): void
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_05_000100_add_assistant_settings.php');
    $migration->up();
}

function assistantSettingsEditor(): void
{
    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);
}

function assistantRawApiKeyColumn(): ?string
{
    return DB::table('settings')->where('key', AssistantSettings::API_KEY)->value('value');
}

beforeEach(function () {
    Setting::query()->where('group', AssistantSettings::GROUP)->delete();
});

test('migrasi membuat seluruh kunci grup assistant tanpa seeder', function () {
    runAssistantSettingsMigration();

    foreach (AssistantSettings::definitions() as $key => $definition) {
        $setting = Setting::query()->where('key', $key)->first();

        expect($setting)->not->toBeNull()
            ->and($setting->group)->toBe(AssistantSettings::GROUP)
            ->and($setting->type)->toBe($definition['type']);
    }
});

test('nilai awal assistant mengikuti default terdokumentasi', function () {
    runAssistantSettingsMigration();

    expect(Setting::get('assistant_enabled'))->toBeFalse()
        ->and(Setting::get('assistant_mode'))->toBe('off')
        ->and(Setting::get('assistant_base_url'))->toBe('')
        ->and(Setting::get('assistant_model'))->toBe('')
        ->and(Setting::get(AssistantSettings::API_KEY))->toBeNull()
        ->and(Setting::get('assistant_supports_tools'))->toBeFalse()
        ->and(Setting::get('assistant_supports_stream_usage'))->toBeFalse()
        ->and(Setting::get('assistant_max_context_units'))->toBe(16000)
        ->and(Setting::get('assistant_max_output_units'))->toBe(2048)
        ->and(Setting::get('assistant_daily_budget_units'))->toBe(100000)
        ->and(Setting::get('assistant_timeout_connect'))->toBe(5)
        ->and(Setting::get('assistant_timeout_total'))->toBe(90)
        ->and(Setting::get('assistant_pseudonymize_people'))->toBeFalse()
        ->and(Setting::get('assistant_price_input_per_million'))->toBe('')
        ->and(Setting::get('assistant_price_output_per_million'))->toBe('');
});

test('migrasi assistant idempoten dan tidak menimpa nilai admin', function () {
    runAssistantSettingsMigration();
    Setting::set('assistant_max_context_units', 4096);

    runAssistantSettingsMigration();

    expect(Setting::query()->where('key', 'assistant_max_context_units')->count())->toBe(1)
        ->and(Setting::get('assistant_max_context_units'))->toBe(4096);
});

test('nama kunci non-rahasia assistant tidak memuat kata yang tersaring audit', function () {
    foreach (AssistantSettings::keys() as $key) {
        if ($key === AssistantSettings::API_KEY) {
            continue;
        }

        expect($key)->not->toMatch('/password|secret|token|api_?key|credential/i');
    }
});

test('api key assistant disimpan terenkripsi dan dibaca kembali sebagai plaintext', function () {
    runAssistantSettingsMigration();

    Setting::set(AssistantSettings::API_KEY, 'sk-rahasia-contoh-1234');

    $raw = assistantRawApiKeyColumn();

    expect($raw)->not->toBeNull()
        ->and($raw)->not->toContain('sk-rahasia-contoh-1234')
        ->and(Crypt::decryptString($raw))->toBe('sk-rahasia-contoh-1234')
        ->and(Setting::get(AssistantSettings::API_KEY))->toBe('sk-rahasia-contoh-1234');
});

test('string kosong dan null untuk tipe encrypted tersimpan sebagai null tanpa DecryptException', function (mixed $empty) {
    runAssistantSettingsMigration();

    Setting::set(AssistantSettings::API_KEY, 'sk-sementara-5678');
    Setting::set(AssistantSettings::API_KEY, $empty);

    expect(assistantRawApiKeyColumn())->toBeNull()
        ->and(Setting::get(AssistantSettings::API_KEY))->toBeNull();
})->with([
    'string kosong' => [''],
    'null' => [null],
]);

test('nilai encrypted yang rusak dibaca sebagai null tanpa melempar exception', function () {
    runAssistantSettingsMigration();

    DB::table('settings')->where('key', AssistantSettings::API_KEY)->update(['value' => 'bukan-cipher']);

    expect(Setting::get(AssistantSettings::API_KEY))->toBeNull();
});

test('GET admin-settings memasking api key dan tidak membocorkan nilai mentah', function () {
    runAssistantSettingsMigration();
    Setting::set(AssistantSettings::API_KEY, 'sk-contoh-abcd');
    assistantSettingsEditor();

    $response = $this->getJson('/api/admin-settings')->assertOk();

    $response->assertJsonPath('settings.assistant.assistant_api_key', [
        'is_set' => true,
        'last4' => 'abcd',
    ]);
    expect($response->getContent())->not->toContain('sk-contoh-abcd');
});

test('GET admin-settings mengembalikan is_set false saat api key belum diisi', function () {
    runAssistantSettingsMigration();
    assistantSettingsEditor();

    $this->getJson('/api/admin-settings')
        ->assertOk()
        ->assertJsonPath('settings.assistant.assistant_api_key', [
            'is_set' => false,
            'last4' => null,
        ]);
});

test('PUT admin-settings menyimpan api key baru terenkripsi', function () {
    runAssistantSettingsMigration();
    assistantSettingsEditor();

    $this->putJson('/api/admin-settings', [
        AssistantSettings::API_KEY => 'sk-baru-wxyz',
    ])->assertOk();

    expect(Crypt::decryptString(assistantRawApiKeyColumn()))->toBe('sk-baru-wxyz');

    $this->getJson('/api/admin-settings')
        ->assertJsonPath('settings.assistant.assistant_api_key', ['is_set' => true, 'last4' => 'wxyz']);
});

test('PUT admin-settings tanpa api key atau dengan string kosong tidak menimpa kunci lama', function (array $payload) {
    runAssistantSettingsMigration();
    Setting::set(AssistantSettings::API_KEY, 'sk-lama-9999');
    assistantSettingsEditor();

    $this->putJson('/api/admin-settings', $payload)->assertOk();

    expect(Setting::get(AssistantSettings::API_KEY))->toBe('sk-lama-9999');
})->with([
    'tidak dikirim' => [['assistant_model' => 'model-contoh']],
    'string kosong' => [[AssistantSettings::API_KEY => '', 'assistant_model' => 'model-contoh']],
]);

test('PUT admin-settings dengan assistant_api_key_clear menghapus kunci', function () {
    runAssistantSettingsMigration();
    Setting::set(AssistantSettings::API_KEY, 'sk-hapus-4321');
    assistantSettingsEditor();

    $this->putJson('/api/admin-settings', [
        AssistantSettings::API_KEY_CLEAR => true,
    ])->assertOk();

    expect(assistantRawApiKeyColumn())->toBeNull()
        ->and(Setting::get(AssistantSettings::API_KEY))->toBeNull();

    $this->getJson('/api/admin-settings')
        ->assertJsonPath('settings.assistant.assistant_api_key', ['is_set' => false, 'last4' => null]);
});

test('audit log menyembunyikan value api key tetapi tetap mencatat kuota assistant', function () {
    runAssistantSettingsMigration();
    assistantSettingsEditor();

    $this->putJson('/api/admin-settings', [
        AssistantSettings::API_KEY => 'sk-audit-0000',
        'assistant_max_context_units' => 32000,
        'assistant_max_output_units' => 4096,
    ])->assertOk();

    $apiKeyActivity = Activity::query()
        ->where('subject_type', Setting::class)
        ->whereIn('subject_id', Setting::query()->where('key', AssistantSettings::API_KEY)->select('id'))
        ->latest('id')
        ->first();

    expect($apiKeyActivity)->not->toBeNull()
        ->and($apiKeyActivity->attribute_changes)->not->toHaveKey('attributes.value')
        ->and(json_encode($apiKeyActivity->attribute_changes))->not->toContain('sk-audit-0000');

    foreach ([
        'assistant_max_context_units' => '32000',
        'assistant_max_output_units' => '4096',
    ] as $key => $newValue) {
        $activity = Activity::query()
            ->where('subject_type', Setting::class)
            ->whereIn('subject_id', Setting::query()->where('key', $key)->select('id'))
            ->latest('id')
            ->first();

        expect($activity)->not->toBeNull()
            ->and($activity->attribute_changes['attributes']['value'])->toBe($newValue);
    }
});

test('permission assistant.use dan assistant.admin ada setelah migrasi', function () {
    $migration = require database_path('migrations/2026_12_05_000200_add_assistant_permissions.php');
    $migration->up();
    $migration->up();

    $use = Permission::query()->where('name', 'assistant.use')->first();
    $admin = Permission::query()->where('name', 'assistant.admin')->first();
    $parent = Permission::query()->where('name', 'assistant')->first();

    expect($use)->not->toBeNull()
        ->and($admin)->not->toBeNull()
        ->and($use->parent_id)->toBe($parent->id)
        ->and($admin->parent_id)->toBe($parent->id)
        ->and(Permission::query()->whereIn('name', ['assistant.use', 'assistant.admin'])->count())->toBe(2);
});

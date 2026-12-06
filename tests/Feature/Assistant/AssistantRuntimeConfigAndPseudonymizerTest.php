<?php

use App\Assistant\AssistantSettings;
use App\Models\Setting;
use App\Services\Assistant\AssistantRuntimeConfig;
use App\Services\Assistant\PersonPseudonymizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Tulis satu baris Setting grup assistant. Dipakai langsung (bukan lewat migrasi)
 * agar test tidak bergantung pada data default yang mungkin sudah ada.
 */
function putAssistantSetting(string $key, string $type, ?string $value): void
{
    Setting::query()->updateOrCreate(
        ['key' => $key],
        ['group' => AssistantSettings::GROUP, 'type' => $type, 'value' => $value],
    );
}

beforeEach(function () {
    Setting::query()->where('group', AssistantSettings::GROUP)->delete();

    config()->set('assistant.allow_cloud', false);
    config()->set('assistant.base_url', 'http://127.0.0.1:11434/v1/');
    config()->set('assistant.model', 'model-contoh');
    config()->set('assistant.api_key', null);
    config()->set('assistant.timeout_connect', 5);
    config()->set('assistant.timeout_total', 90);
    config()->set('assistant.max_tool_steps', 4);
    config()->set('assistant.queue_connection', 'assistant');
    config()->set('assistant.queue', 'assistant');
});

// ---------------------------------------------------------------------------
// AssistantRuntimeConfig
// ---------------------------------------------------------------------------

test('runtime config jatuh ke config bila setting DB belum ada', function () {
    $config = new AssistantRuntimeConfig;

    expect($config->baseUrl())->toBe('http://127.0.0.1:11434/v1')
        ->and($config->model())->toBe('model-contoh')
        ->and($config->apiKey())->toBeNull()
        ->and($config->timeoutConnect())->toBe(5)
        ->and($config->timeoutTotal())->toBe(90)
        ->and($config->maxToolSteps())->toBe(4)
        ->and($config->queueConnection())->toBe('assistant')
        ->and($config->queueName())->toBe('assistant')
        ->and($config->provider())->toBe('openai_compatible');
});

test('setting DB meng-override nilai config', function () {
    putAssistantSetting('assistant_base_url', 'string', 'http://ai.perusahaan.contoh/v1');
    putAssistantSetting('assistant_model', 'string', 'model-lain');
    putAssistantSetting('assistant_timeout_total', 'integer', '120');
    putAssistantSetting('assistant_max_context_units', 'integer', '8000');
    putAssistantSetting('assistant_daily_budget_units', 'integer', '5000');
    putAssistantSetting('assistant_supports_tools', 'boolean', '1');
    putAssistantSetting('assistant_pseudonymize_people', 'boolean', '1');
    putAssistantSetting('assistant_price_input_per_million', 'string', '1.5');

    $config = new AssistantRuntimeConfig;

    expect($config->baseUrl())->toBe('http://ai.perusahaan.contoh/v1')
        ->and($config->model())->toBe('model-lain')
        ->and($config->timeoutTotal())->toBe(120)
        ->and($config->maxContextUnits())->toBe(8000)
        ->and($config->dailyBudgetUnits())->toBe(5000)
        ->and($config->supportsTools())->toBeTrue()
        ->and($config->pseudonymizePeople())->toBeTrue()
        ->and($config->pricePerMillionInput())->toBe(1.5)
        ->and($config->pricePerMillionOutput())->toBeNull();
});

test('setting DB string kosong jatuh kembali ke config', function () {
    putAssistantSetting('assistant_base_url', 'string', '');
    putAssistantSetting('assistant_model', 'string', '');

    $config = new AssistantRuntimeConfig;

    expect($config->baseUrl())->toBe('http://127.0.0.1:11434/v1')
        ->and($config->model())->toBe('model-contoh');
});

test('allowCloud tetap terkunci di config walau DB menyatakan lain (O5)', function () {
    config()->set('assistant.allow_cloud', false);
    putAssistantSetting('assistant_enabled', 'boolean', '1');
    putAssistantSetting('assistant_mode', 'string', AssistantSettings::MODE_LLM);
    putAssistantSetting('assistant_allow_cloud', 'boolean', '1');

    expect((new AssistantRuntimeConfig)->allowCloud())->toBeFalse();

    config()->set('assistant.allow_cloud', true);

    expect((new AssistantRuntimeConfig)->allowCloud())->toBeTrue();
});

test('isLlmActive false saat nonaktif atau mode guide_only', function () {
    putAssistantSetting('assistant_enabled', 'boolean', '0');
    putAssistantSetting('assistant_mode', 'string', AssistantSettings::MODE_LLM);
    expect((new AssistantRuntimeConfig)->isLlmActive())->toBeFalse();

    putAssistantSetting('assistant_enabled', 'boolean', '1');
    putAssistantSetting('assistant_mode', 'string', AssistantSettings::MODE_GUIDE_ONLY);
    expect((new AssistantRuntimeConfig)->isLlmActive())->toBeFalse();

    putAssistantSetting('assistant_mode', 'string', AssistantSettings::MODE_LLM);
    expect((new AssistantRuntimeConfig)->isLlmActive())->toBeTrue();
});

test('mode tidak dikenal diperlakukan sebagai off', function () {
    putAssistantSetting('assistant_mode', 'string', 'bebas');

    expect((new AssistantRuntimeConfig)->mode())->toBe(AssistantSettings::MODE_OFF);
});

test('api key dibaca dari setting terenkripsi dan fallback ke config', function () {
    putAssistantSetting(AssistantSettings::API_KEY, 'encrypted', Crypt::encryptString('rahasia-db'));

    expect((new AssistantRuntimeConfig)->apiKey())->toBe('rahasia-db');

    Setting::query()->where('key', AssistantSettings::API_KEY)->delete();
    config()->set('assistant.api_key', 'rahasia-env');

    expect((new AssistantRuntimeConfig)->apiKey())->toBe('rahasia-env');
});

test('__debugInfo tidak membocorkan api key', function () {
    putAssistantSetting(AssistantSettings::API_KEY, 'encrypted', Crypt::encryptString('sk-rahasia-123'));

    $config = new AssistantRuntimeConfig;
    $dump = print_r($config, true) . json_encode($config->__debugInfo());

    expect($config->__debugInfo()['api_key'])->toBe('[REDACTED]')
        ->and($dump)->not->toContain('sk-rahasia-123');
});

test('toLlmRuntimeOverrides memuat nilai efektif untuk klien LLM', function () {
    putAssistantSetting('assistant_model', 'string', 'model-override');

    $overrides = (new AssistantRuntimeConfig)->toLlmRuntimeOverrides();

    expect($overrides['base_url'])->toBe('http://127.0.0.1:11434/v1')
        ->and($overrides['model'])->toBe('model-override')
        ->and($overrides['allow_cloud'])->toBeFalse()
        ->and($overrides['timeout_total'])->toBe(90);
});

// ---------------------------------------------------------------------------
// PersonPseudonymizer
// ---------------------------------------------------------------------------

test('mask mengganti nama dengan token deterministik dan restore mengembalikannya', function () {
    $p = new PersonPseudonymizer;

    $masked = $p->mask('Budi Santoso dan Siti minta cuti. Budi Santoso setuju.', ['Budi Santoso', 'Siti']);

    expect($masked)->toBe('P1 dan P2 minta cuti. P1 setuju.')
        ->and($p->restore($masked))->toBe('Budi Santoso dan Siti minta cuti. Budi Santoso setuju.');
});

test('nama bertumpuk: nama terpanjang diganti dulu, tidak terpotong', function () {
    $p = new PersonPseudonymizer;

    $masked = $p->mask('Budi Santoso dan Budi.', ['Budi', 'Budi Santoso']);

    // Token mengikuti urutan input (Budi=P1, Budi Santoso=P2), tetapi penggantian
    // memakai nama terpanjang dulu sehingga "Budi Santoso" tidak terpotong jadi "P1 Santoso".
    expect($masked)->toBe('P2 dan P1.')
        ->and($masked)->not->toContain('Santoso')
        ->and($p->restore($masked))->toBe('Budi Santoso dan Budi.');
});

test('maskArray memproses payload tool JSON secara rekursif', function () {
    $p = new PersonPseudonymizer;

    $payload = [
        'nama' => 'Budi Santoso',
        'detail' => ['pemohon' => 'Budi Santoso', 'jumlah' => 3, 'aktif' => true],
        'daftar' => ['Siti', 'Budi Santoso'],
    ];

    $masked = $p->maskArray($payload, ['Budi Santoso', 'Siti']);

    expect($masked)->toBe([
        'nama' => 'P1',
        'detail' => ['pemohon' => 'P1', 'jumlah' => 3, 'aktif' => true],
        'daftar' => ['P2', 'P1'],
    ]);
});

test('dengan sepuluh nama restore P1 tidak merusak P10', function () {
    $p = new PersonPseudonymizer;

    $names = [];
    for ($i = 1; $i <= 10; $i++) {
        $names[] = 'Orang' . chr(64 + $i) . 'Contoh';
    }

    $text = implode(' | ', $names);
    $masked = $p->mask($text, $names);

    expect($masked)->toContain('P10')
        ->and($p->restore($masked))->toBe($text);
});

test('restore P1 tidak mengenai P10 secara langsung', function () {
    $p = new PersonPseudonymizer;

    $names = ['Ani Lestari', 'Bagas Pratama', 'Cahya Nugraha', 'Dewi Anggraini', 'Eko Prasetyo',
        'Fajar Hidayat', 'Gita Sari', 'Hendra Wijaya', 'Indah Permata', 'Joko Susilo'];

    $p->mask(implode(', ', $names), $names);

    expect($p->restore('P1 lalu P10 lalu P11'))->toBe('Ani Lestari lalu Joko Susilo lalu P11');
});

test('nama berulang dalam satu giliran mendapat token yang sama (idempoten)', function () {
    $p = new PersonPseudonymizer;

    $first = $p->mask('Siti Aminah', ['Siti Aminah']);
    $second = $p->mask('Siti Aminah lagi', ['Siti Aminah', 'Siti Aminah']);

    expect($first)->toBe('P1')
        ->and($second)->toBe('P1 lagi');
});

test('nama kosong atau kurang dari dua karakter diabaikan', function () {
    $p = new PersonPseudonymizer;

    expect($p->mask('A dan Budi', ['A', '', '   ', 'Budi']))->toBe('A dan P1');
});

test('batas kata: nama tidak diganti di tengah kata lain', function () {
    $p = new PersonPseudonymizer;

    expect($p->mask('Budiman datang', ['Budi']))->toBe('Budiman datang');
});

test('awalan kustom CRM_P tidak bertabrakan dengan token P orkestrator', function () {
    $crm = new PersonPseudonymizer(prefix: 'CRM_P');

    $masked = $crm->mask('Rendra Wijaya dan Sinta Lestari', ['Rendra Wijaya', 'Sinta Lestari']);

    // Token CRM_P tidak boleh dikenali sebagai P1/P2 oleh orkestrator (underscore masuk batas kata).
    $orchestrator = new PersonPseudonymizer;
    $orchestrator->mask('Budi Santoso', ['Budi Santoso']);

    expect($masked)->toBe('CRM_P1 dan CRM_P2')
        ->and($orchestrator->restore($masked))->toBe('CRM_P1 dan CRM_P2')
        ->and($crm->restore($masked))->toBe('Rendra Wijaya dan Sinta Lestari');
});

test('nonaktif: seluruh method menjadi no-op', function () {
    $p = new PersonPseudonymizer(enabled: false);

    expect($p->isEnabled())->toBeFalse()
        ->and($p->mask('Budi Santoso', ['Budi Santoso']))->toBe('Budi Santoso')
        ->and($p->maskArray(['a' => 'Budi Santoso'], ['Budi Santoso']))->toBe(['a' => 'Budi Santoso'])
        ->and($p->restore('P1'))->toBe('P1');
});

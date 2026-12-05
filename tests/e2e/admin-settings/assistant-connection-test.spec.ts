import { expect, test, type Page, type Route } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { login } from '../helpers';

const TEST_FIXTURE_EMAIL = 'assistant-connection-test@example.com';
const TEST_FIXTURE_PASSWORD = 'password';
const TEST_BASE_URL = 'https://llm.perusahaan.contoh/v1';
const TEST_MODEL = 'model-contoh';
const RAW_API_KEY = 'e2e-uji-koneksi-774-abcd';

const CONNECTION_OK = {
    ok: true,
    status: 'ok',
    supports_tools: true,
    latency_ms: 123,
    error_code: null,
    model: TEST_MODEL,
    message: 'assistant.test.supports_tools',
};

const CONNECTION_CLOUD_DISABLED = {
    ok: false,
    status: 'failed',
    supports_tools: false,
    latency_ms: 4,
    error_code: 'assistant.cloud_disabled',
    model: null,
    message: 'assistant.cloud_disabled',
};

const CHAT_OK = {
    ok: true,
    reply: 'Halo, saya membaca pesan uji ini.',
    model: TEST_MODEL,
    latency_ms: 210,
    finish_reason: 'stop',
    usage: { input_tokens: 18, output_tokens: 9 },
    error_code: null,
    message: 'assistant.test_chat.success',
};

const CHAT_CONNECTION_FAILED = {
    ok: false,
    reply: null,
    model: null,
    latency_ms: 7,
    finish_reason: null,
    usage: null,
    error_code: 'assistant.connection_error',
    message: 'assistant.connection_error',
};

function ensureFixtureUser(): void {
    const php = [
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${TEST_FIXTURE_PASSWORD}');`,
        `$perms = \\App\\Models\\Permission::whereIn('name', ['admin_setting', 'admin_setting.edit'])`,
        `    ->get()->keyBy('name');`,
        `$user = \\App\\Models\\User::updateOrCreate(['email' => '${TEST_FIXTURE_EMAIL}'], [`,
        `    'name' => 'Assistant Connection Test', 'password' => $hash, 'email_verified_at' => now(),`,
        `]);`,
        `$code = 'EMP-' . strtoupper(substr(md5('${TEST_FIXTURE_EMAIL}'), 0, 8));`,
        `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `    'employee_id' => $code, 'name' => 'Assistant Connection Test', 'email' => '${TEST_FIXTURE_EMAIL}',`,
        `]);`,
        `$emp->permissions()->sync(collect(['admin_setting', 'admin_setting.edit'])->map(fn ($n) => $perms[$n]->id)->all());`,
    ].join('\n');

    execFileSync('./vendor/bin/sail', ['artisan', 'tinker', `--execute=${php}`], {
        stdio: 'inherit',
    });
}

async function openAssistantPanel(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await page.goto('/admin-settings?group=assistant');
    await expect(page.getByTestId('assistant-settings-form')).toBeVisible();

    await page.getByTestId('assistant-mode').click();
    await page.getByRole('option', { name: 'Penyedia LLM' }).click();

    await page.locator('input[name="assistant_base_url"]').fill(TEST_BASE_URL);
    await page.locator('input[name="assistant_model"]').fill(TEST_MODEL);
    await page.getByTestId('assistant-api-key-input').fill(RAW_API_KEY);
}

async function fulfillJson(route: Route, status: number, body: unknown): Promise<void> {
    await route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify(body),
    });
}

test.describe('Assistant connection & chat trial (Admin Settings)', () => {
    test.beforeAll(() => {
        ensureFixtureUser();
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_FIXTURE_EMAIL, TEST_FIXTURE_PASSWORD, {
            requireDashboard: false,
        });
    });

    test('Tes Koneksi sukses menampilkan latensi, model, dan dukungan tool calling', async ({
        page,
    }) => {
        await page.route('**/api/admin-settings/test-assistant', (route) =>
            fulfillJson(route, 200, CONNECTION_OK),
        );

        await openAssistantPanel(page);
        await page.getByTestId('assistant-test-connection-button').click();

        const result = page.getByTestId('assistant-test-connection-result');
        await expect(result).toBeVisible();
        await expect(result).toContainText('Koneksi berhasil');
        await expect(result).toContainText('123 ms');
        await expect(result).toContainText(TEST_MODEL);
        await expect(result).toContainText('Didukung');
        expect(await page.content()).not.toContain(RAW_API_KEY);
    });

    test('Tes Koneksi cloud_disabled menampilkan panduan host privat dan ASSISTANT_ALLOW_CLOUD', async ({
        page,
    }) => {
        await page.route('**/api/admin-settings/test-assistant', (route) =>
            fulfillJson(route, 422, CONNECTION_CLOUD_DISABLED),
        );

        await openAssistantPanel(page);
        await page.getByTestId('assistant-test-connection-button').click();

        const error = page.getByTestId('assistant-test-connection-error');
        await expect(error).toBeVisible();
        await expect(error).toContainText('ASSISTANT_ALLOW_CLOUD=true');
        await expect(error).toContainText('RFC1918');
    });

    test('Uji Coba Chat sukses menampilkan balasan model dan pemakaian token', async ({
        page,
    }) => {
        await page.route('**/api/admin-settings/test-assistant-chat', (route) =>
            fulfillJson(route, 200, CHAT_OK),
        );

        await openAssistantPanel(page);
        await page
            .getByTestId('assistant-test-chat-prompt')
            .fill('Halo, apakah Anda bisa membaca pesan ini?');
        await page.getByTestId('assistant-test-chat-submit').click();

        const result = page.getByTestId('assistant-test-chat-result');
        await expect(result).toBeVisible();
        await expect(result).toContainText('Halo, saya membaca pesan uji ini.');
        await expect(result).toContainText('210 ms');
        await expect(result).toContainText('masuk 18 / keluar 9');
        expect(await page.content()).not.toContain(RAW_API_KEY);
    });

    test('Uji Coba Chat gagal menampilkan pesan error terjemahan, bukan teks mentah', async ({
        page,
    }) => {
        await page.route('**/api/admin-settings/test-assistant-chat', (route) =>
            fulfillJson(route, 422, CHAT_CONNECTION_FAILED),
        );

        await openAssistantPanel(page);
        await page
            .getByTestId('assistant-test-chat-prompt')
            .fill('Uji koneksi chat');
        await page.getByTestId('assistant-test-chat-submit').click();

        const error = page.getByTestId('assistant-test-chat-error');
        await expect(error).toBeVisible();
        await expect(error).toContainText('Gagal terhubung ke penyedia');
        await expect(error).not.toContainText('assistant.connection_error');
    });
});

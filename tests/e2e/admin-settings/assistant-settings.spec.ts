import { expect, test, type Page, type Response } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { expectResponseOk, login } from '../helpers';

const ASSISTANT_FULL_EMAIL = 'assistant-settings@example.com';
const ASSISTANT_FIXTURE_PASSWORD = 'password';
const ASSISTANT_BASE_URL = 'https://llm.perusahaan.contoh/v1';
const ASSISTANT_MODEL = 'model-contoh';
// Nilai unik agar pemeriksaan "tidak bocor ke DOM" tidak bisa lolos kebetulan.
const RAW_API_KEY = 'e2e-rahasia-881-xyz9';

function ensureAssistantFixtures(): void {
    const php = [
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${ASSISTANT_FIXTURE_PASSWORD}');`,
        `$perms = \\App\\Models\\Permission::whereIn('name', ['admin_setting', 'admin_setting.edit'])`,
        `    ->get()->keyBy('name');`,
        `$user = \\App\\Models\\User::updateOrCreate(['email' => '${ASSISTANT_FULL_EMAIL}'], [`,
        `    'name' => 'Assistant Settings', 'password' => $hash, 'email_verified_at' => now(),`,
        `]);`,
        `$code = 'EMP-' . strtoupper(substr(md5('${ASSISTANT_FULL_EMAIL}'), 0, 8));`,
        `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `    'employee_id' => $code, 'name' => 'Assistant Settings', 'email' => '${ASSISTANT_FULL_EMAIL}',`,
        `]);`,
        `$emp->permissions()->sync(collect(['admin_setting', 'admin_setting.edit'])->map(fn ($n) => $perms[$n]->id)->all());`,
    ].join('\n');

    execFileSync(
        './vendor/bin/sail',
        ['artisan', 'tinker', `--execute=${php}`],
        {
            stdio: 'inherit',
        },
    );
}

async function openAssistantSettings(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await page.goto('/admin-settings?group=assistant');
    await expect(page.getByTestId('assistant-settings-form')).toBeVisible();
}

/**
 * Mengembalikan state kunci dan mode ke kondisi awal sebelum setiap test.
 * Dipanggil lewat UI-independent PUT agar test tidak bergantung urutan.
 */
async function resetAssistantSettingsViaApi(page: Page): Promise<void> {
    await page.goto('/admin-settings?group=assistant');
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token).toBeTruthy();

    const response = await page.request.put('/api/admin-settings', {
        data: {
            assistant_enabled: '0',
            assistant_mode: 'off',
            assistant_api_key_clear: '1',
        },
        headers: {
            Authorization: `Bearer ${token}`,
            Accept: 'application/json',
        },
    });
    expect(
        response.ok(),
        `reset assistant (${response.status()})`,
    ).toBeTruthy();
}

async function saveAssistant(page: Page): Promise<void> {
    const responsePromise = page.waitForResponse(
        (response: Response) =>
            response.url().includes('/api/admin-settings') &&
            ['POST', 'PUT'].includes(response.request().method()),
    );

    await page.getByTestId('save-assistant-settings').click();

    await expectResponseOk(await responsePromise);
}

test.describe('Assistant settings (Admin Settings)', () => {
    test.beforeAll(() => {
        ensureAssistantFixtures();
    });

    test.beforeEach(async ({ page }) => {
        await login(page, ASSISTANT_FULL_EMAIL, ASSISTANT_FIXTURE_PASSWORD, {
            requireDashboard: false,
        });
        await resetAssistantSettingsViaApi(page);
    });

    test('bagian Asisten AI tampil dan panel penyedia muncul saat mode LLM', async ({
        page,
    }) => {
        await openAssistantSettings(page);

        await expect(page.getByTestId('assistant-enabled')).toBeVisible();
        await expect(page.getByTestId('assistant-mode')).toBeVisible();
        await expect(page.getByTestId('assistant-provider-fields')).toHaveCount(
            0,
        );

        await page.getByTestId('assistant-mode').click();
        await page.getByRole('option', { name: 'Penyedia LLM' }).click();

        await expect(
            page.getByTestId('assistant-provider-fields'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="assistant_base_url"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="assistant_model"]'),
        ).toBeVisible();
    });

    test('simpan konfigurasi, masker kunci tampil setelah muat ulang, dan nilai mentah tidak bocor', async ({
        page,
    }) => {
        await openAssistantSettings(page);

        await page.getByTestId('assistant-enabled').click();
        await page.getByTestId('assistant-mode').click();
        await page.getByRole('option', { name: 'Penyedia LLM' }).click();

        await page
            .locator('input[name="assistant_base_url"]')
            .fill(ASSISTANT_BASE_URL);
        await page
            .locator('input[name="assistant_model"]')
            .fill(ASSISTANT_MODEL);
        await page.getByTestId('assistant-api-key-input').fill(RAW_API_KEY);

        await saveAssistant(page);

        await page.reload();
        await expect(page.getByTestId('assistant-settings-form')).toBeVisible();

        await expect(
            page.getByTestId('assistant-api-key-status'),
        ).toContainText('••••xyz9');
        await expect(
            page.locator('input[name="assistant_base_url"]'),
        ).toHaveValue(ASSISTANT_BASE_URL);
        await expect(page.locator('input[name="assistant_model"]')).toHaveValue(
            ASSISTANT_MODEL,
        );

        // Nilai kunci mentah tidak boleh muncul di mana pun dalam HTML.
        expect(await page.content()).not.toContain(RAW_API_KEY);
    });

    test('simpan ulang dengan input kunci kosong mempertahankan status kunci tersimpan', async ({
        page,
    }) => {
        await openAssistantSettings(page);

        await page.getByTestId('assistant-mode').click();
        await page.getByRole('option', { name: 'Penyedia LLM' }).click();
        await page.getByTestId('assistant-api-key-input').fill(RAW_API_KEY);
        await saveAssistant(page);

        await page.reload();
        await expect(
            page.getByTestId('assistant-api-key-status'),
        ).toContainText('••••xyz9');

        // Input kunci dibiarkan kosong: kunci lama tidak boleh tertimpa.
        await page
            .locator('input[name="assistant_base_url"]')
            .fill(ASSISTANT_BASE_URL);
        await saveAssistant(page);

        await page.reload();
        await expect(
            page.getByTestId('assistant-api-key-status'),
        ).toContainText('••••xyz9');
    });

    test('tombol hapus kunci mengembalikan status Belum diatur setelah disimpan', async ({
        page,
    }) => {
        await openAssistantSettings(page);

        await page.getByTestId('assistant-mode').click();
        await page.getByRole('option', { name: 'Penyedia LLM' }).click();
        await page.getByTestId('assistant-api-key-input').fill(RAW_API_KEY);
        await saveAssistant(page);

        await page.reload();
        await expect(
            page.getByTestId('assistant-api-key-status'),
        ).toContainText('••••xyz9');

        await page.getByTestId('assistant-api-key-clear-toggle').click();
        await expect(
            page.getByTestId('assistant-api-key-status'),
        ).toContainText('Akan dihapus saat disimpan');

        await saveAssistant(page);

        await page.reload();
        await expect(page.getByTestId('assistant-api-key-status')).toHaveText(
            'Belum diatur',
        );
    });
});

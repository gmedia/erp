import { expect, test, type Page, type Route } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { expectResponseOk, login } from '../helpers';

/**
 * E2E Asisten AI (F0c-3, issue #938).
 *
 * Mandiri dan deterministik: tanpa penyedia LLM nyata. Jawaban LLM dipalsukan
 * lewat `page.route()`. Pencarian panduan (mode `guide_only`) memakai backend
 * `KnowledgeSearch` yang nyata. Pengaturan `assistant_enabled`/`assistant_mode`
 * dipulihkan di `afterAll`, dan percakapan uji dihapus.
 */

const ASSISTANT_E2E_EMAIL = 'assistant-e2e@example.com';
const ASSISTANT_E2E_PASSWORD = 'password';

const CHAT_LINK_LABEL = 'Peminjaman Kendaraan';
const INTERNAL_PATH = '/vehicle-loans/dashboard';
const INTERNAL_HREF = `${INTERNAL_PATH}?status=pickup_done`;
const EXTERNAL_URL = 'https://evil.example/phish';
const EXTERNAL_LABEL = 'Tautan Luar';

const MARKDOWN_ANSWER = [
    `Buka [${CHAT_LINK_LABEL}](${INTERNAL_HREF}) untuk melihat daftar.`,
    '',
    `Jangan ikuti [${EXTERNAL_LABEL}](${EXTERNAL_URL}).`,
].join('\n');

const LABELS = {
    open: 'Tanya Asisten',
    guideInput: 'Contoh: cara membuat purchase order',
    guideSearch: 'Cari',
    guideOpen: 'Buka panduan',
    menu: 'Asisten AI',
    usageTab: 'Pemakaian & Statistik',
};

let originalSettings: { enabled: string; mode: string } | null = null;

function ensureAssistantE2eFixtures(): void {
    const php = [
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${ASSISTANT_E2E_PASSWORD}');`,
        `$names = ['admin_setting', 'admin_setting.edit', 'assistant.use', 'assistant.admin'];`,
        `$perms = \\App\\Models\\Permission::whereIn('name', $names)->get()->keyBy('name');`,
        `$user = \\App\\Models\\User::updateOrCreate(['email' => '${ASSISTANT_E2E_EMAIL}'], [`,
        `    'name' => 'Assistant E2E', 'password' => $hash, 'email_verified_at' => now(),`,
        `]);`,
        `$code = 'EMP-' . strtoupper(substr(md5('${ASSISTANT_E2E_EMAIL}'), 0, 8));`,
        `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `    'employee_id' => $code, 'name' => 'Assistant E2E', 'email' => '${ASSISTANT_E2E_EMAIL}',`,
        `]);`,
        `$emp->permissions()->sync(collect($names)->map(fn ($n) => $perms[$n]->id)->all());`,
    ].join('\n');

    execFileSync(
        './vendor/bin/sail',
        ['artisan', 'tinker', `--execute=${php}`],
        {
            stdio: 'inherit',
        },
    );
}

async function readAssistantSettings(
    page: Page,
): Promise<{ enabled: string; mode: string }> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token).toBeTruthy();

    const response = await page.request.get(
        '/api/admin-settings?group=assistant',
        {
            headers: {
                Authorization: `Bearer ${token}`,
                Accept: 'application/json',
            },
        },
    );
    expect(
        response.ok(),
        `read assistant settings (${response.status()})`,
    ).toBeTruthy();

    const body = (await response.json()) as {
        settings?: { assistant?: Record<string, unknown> };
    };
    const data = body.settings?.assistant ?? {};

    return {
        enabled: data.assistant_enabled ? '1' : '0',
        mode:
            typeof data.assistant_mode === 'string'
                ? data.assistant_mode
                : 'off',
    };
}

async function writeAssistantSettings(
    page: Page,
    values: { enabled: '0' | '1'; mode: 'off' | 'guide_only' | 'llm' },
): Promise<void> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token).toBeTruthy();

    const response = await page.request.put('/api/admin-settings', {
        data: {
            assistant_enabled: values.enabled,
            assistant_mode: values.mode,
        },
        headers: {
            Authorization: `Bearer ${token}`,
            Accept: 'application/json',
        },
    });
    expect(
        response.ok(),
        `write assistant settings (${response.status()})`,
    ).toBeTruthy();
}

async function loginAsAssistantUser(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, ASSISTANT_E2E_EMAIL, ASSISTANT_E2E_PASSWORD);
}

async function setAssistantMode(
    page: Page,
    values: { enabled: '0' | '1'; mode: 'off' | 'guide_only' | 'llm' },
): Promise<void> {
    await page.goto('/dashboard');
    await writeAssistantSettings(page, values);
}

async function mockLlmTurn(page: Page): Promise<void> {
    const messageUlid = '01J0000000000000000000ASST1';
    const conversationUlid = '01J0000000000000000000CONV1';
    const userMessageUlid = '01J0000000000000000000USER1';

    const assistantMessage = {
        id: 1,
        ulid: messageUlid,
        role: 'assistant',
        content: null,
        status: 'queued',
        finish_reason: null,
        error_code: null,
        tokens_in: null,
        tokens_out: null,
        tokens_estimated: false,
        created_at: null,
    };

    await page.route('**/api/assistant/conversations', async (route: Route) => {
        if (route.request().method() === 'POST') {
            await route.fulfill({
                status: 201,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: 1,
                    ulid: conversationUlid,
                    title: null,
                    locale: 'id',
                    page_context: null,
                    last_message_at: null,
                    content_purged_at: null,
                    created_at: null,
                }),
            });

            return;
        }

        await route.fallback();
    });

    await page.route(
        `**/api/assistant/conversations/${conversationUlid}`,
        async (route: Route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: 1,
                    ulid: conversationUlid,
                    title: null,
                    locale: 'id',
                    page_context: null,
                    last_message_at: null,
                    content_purged_at: null,
                    created_at: null,
                    messages: [],
                }),
            });
        },
    );

    await page.route(
        `**/api/assistant/conversations/${conversationUlid}/messages`,
        async (route: Route) => {
            await route.fulfill({
                status: 202,
                contentType: 'application/json',
                body: JSON.stringify({
                    message_ulid: messageUlid,
                    conversation_ulid: conversationUlid,
                    user_message: {
                        id: 2,
                        ulid: userMessageUlid,
                        role: 'user',
                        content: 'Cara meminjam kendaraan?',
                        status: 'done',
                        finish_reason: null,
                        error_code: null,
                        tokens_in: null,
                        tokens_out: null,
                        tokens_estimated: false,
                        created_at: null,
                    },
                    assistant_message: assistantMessage,
                }),
            });
        },
    );

    await page.route(
        `**/api/assistant/messages/${messageUlid}/stream*`,
        async (route: Route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                headers: { 'Retry-After': '1' },
                body: JSON.stringify({
                    message_ulid: messageUlid,
                    status: 'done',
                    content: MARKDOWN_ANSWER,
                    finish_reason: 'stop',
                    error_code: null,
                    tokens_in: 10,
                    tokens_out: 20,
                    tokens_estimated: false,
                    last_seq: 1,
                    events: [],
                    finished: true,
                }),
            });
        },
    );
}

test.describe('Asisten AI (menu, panduan, dan LLM)', () => {
    test.beforeAll(() => {
        ensureAssistantE2eFixtures();
    });

    test.beforeEach(async ({ page }) => {
        await loginAsAssistantUser(page);
        if (originalSettings === null) {
            originalSettings = await readAssistantSettings(page);
        }
    });

    test.afterAll(async ({ browser }) => {
        if (originalSettings === null) {
            return;
        }

        const context = await browser.newContext();
        const page = await context.newPage();
        try {
            await loginAsAssistantUser(page);
            await writeAssistantSettings(page, {
                enabled: originalSettings.enabled === '1' ? '1' : '0',
                mode:
                    (originalSettings.mode as 'off' | 'guide_only' | 'llm') ??
                    'off',
            });
        } finally {
            await context.close();
        }
    });

    test('a) asisten nonaktif: tombol "Tanya Asisten" tidak tampil di header', async ({
        page,
    }) => {
        await setAssistantMode(page, { enabled: '0', mode: 'off' });
        await page.goto('/dashboard');

        await expect(page.getByRole('heading').first()).toBeVisible();
        await expect(
            page.getByRole('button', { name: LABELS.open }),
        ).toHaveCount(0);
        await expect(page.getByTestId('assistant-drawer-trigger')).toHaveCount(
            0,
        );
    });

    test('b) mode panduan tanpa LLM: pencarian "peminjaman" menampilkan panduan lokal', async ({
        page,
    }) => {
        await setAssistantMode(page, { enabled: '1', mode: 'guide_only' });
        await page.goto('/dashboard');

        await page.getByRole('button', { name: LABELS.open }).click();
        await expect(page.getByTestId('assistant-drawer')).toBeVisible();

        await page.getByTestId('assistant-guide-input').fill('peminjaman');
        const searchResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/assistant/guides/search') &&
                response.request().method() === 'GET',
        );
        await page.getByTestId('assistant-guide-submit').click();
        await expectResponseOk(await searchResponse);

        const results = page.getByTestId('assistant-guide-results');
        await expect(results).toBeVisible();
        await expect(results).toContainText('/vehicle-loans');

        const openLink = results
            .getByRole('link', { name: LABELS.guideOpen })
            .first();
        await expect(openLink).toBeVisible();
        await expect(openLink).toHaveAttribute('href', /^\/user-guide\?/);
    });

    test('c1) menu sidebar "Asisten AI" menuju /assistant dan tab Pemakaian tampil untuk admin (1280x800)', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await setAssistantMode(page, { enabled: '1', mode: 'llm' });
        await page.goto('/dashboard');

        const sidebar = page.locator('[data-sidebar="content"]');
        const menuLink = sidebar.getByRole('link', {
            name: LABELS.menu,
            exact: true,
        });
        await expect(menuLink).toBeVisible();
        await menuLink.click();

        await expect(page).toHaveURL(/\/assistant$/);
        await expect(page.getByTestId('assistant-tab-usage')).toBeVisible();
        await expect(page.getByTestId('assistant-tab-usage')).toHaveText(
            LABELS.usageTab,
        );
    });

    test('c2) jawaban markdown: tautan internal aktif, tautan eksternal jadi teks (1280x800)', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await mockLlmTurn(page);
        await setAssistantMode(page, { enabled: '1', mode: 'llm' });
        await page.goto('/assistant');

        await page.getByTestId('assistant-new-conversation').click();
        await page
            .getByTestId('assistant-chat-input')
            .fill('Cara meminjam kendaraan?');
        await page.getByTestId('assistant-send').click();

        const messageList = page.getByTestId('assistant-message-list');
        await expect(messageList).toContainText(CHAT_LINK_LABEL);

        const internal = messageList.getByRole('link', {
            name: CHAT_LINK_LABEL,
        });
        await expect(internal).toHaveAttribute('href', INTERNAL_HREF);

        const external = messageList.locator('a', { hasText: EXTERNAL_LABEL });
        await expect(external).toHaveCount(0);
        await expect(messageList).toContainText(EXTERNAL_LABEL);

        await page.evaluate(() => {
            (
                window as unknown as { __assistantMarker: string }
            ).__assistantMarker = 'spa';
        });
        await internal.click();
        await expect(page).toHaveURL(
            new RegExp(`${INTERNAL_PATH}\\?status=pickup_done$`),
        );
        await expect
            .poll(() => page.evaluate(() => window.location.pathname))
            .toBe(INTERNAL_PATH);
        expect(
            await page.evaluate(
                () =>
                    (window as unknown as { __assistantMarker?: string })
                        .__assistantMarker,
            ),
        ).toBe('spa');
    });

    test('c3) jawaban markdown di 390x844: tanpa overflow horizontal', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await mockLlmTurn(page);
        await setAssistantMode(page, { enabled: '1', mode: 'llm' });
        await page.goto('/assistant');

        await page.getByTestId('assistant-mobile-new-conversation').click();
        await page
            .getByTestId('assistant-chat-input')
            .fill('Cara meminjam kendaraan?');
        await page.getByTestId('assistant-send').click();

        const messageList = page.getByTestId('assistant-message-list');
        await expect(messageList).toContainText(CHAT_LINK_LABEL);

        const overflow = await page.evaluate(() => ({
            scrollWidth: document.documentElement.scrollWidth,
            clientWidth: document.documentElement.clientWidth,
        }));
        expect(overflow.scrollWidth).toBeLessThanOrEqual(overflow.clientWidth);
    });
});

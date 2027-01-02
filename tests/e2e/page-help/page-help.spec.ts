import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const HELP_BUTTON = 'page-help-button';
const HELP_PANEL = 'page-help-panel';
const HELP_SUMMARY = 'page-help-summary';
const GUIDE_LINK = 'page-help-guide-link';
const HELP_HIDDEN_KEY = 'erp.page_help_hidden';
const ASSISTANT_ANSWER = 'Penjelasan dari asisten (uji E2E).';

const HELP_PAGES = [
    { path: '/products', slug: 'products' },
    {
        path: '/reports/balance-sheet',
        slug: 'financial-reports',
        expectedHref: '/user-guide?slug=financial-reports#laporan-neraca',
    },
    { path: '/financial-dashboard', slug: 'financial-dashboard' },
];

async function openHelp(
    page: Page,
    path: string,
    slug: string,
    expectedHref?: string,
): Promise<void> {
    await page.goto(path);

    const button = page.getByTestId(HELP_BUTTON);
    await expect(button).toBeVisible({ timeout: 30000 });

    const summaryResponse = page.waitForResponse(
        (response) =>
            response.url().includes(`/api/user-guide/${slug}/summary`) &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );

    await button.click();
    await expectResponseOk(await summaryResponse);

    await expect(page.getByTestId(HELP_PANEL)).toBeVisible();
    await expect(page.getByTestId(HELP_SUMMARY)).toContainText(/\S/);
    await expect(page.getByTestId(GUIDE_LINK)).toHaveAttribute(
        'href',
        expectedHref ?? `/user-guide?slug=${slug}`,
    );
}

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
    });

    await login(page);
    await page.evaluate((key) => localStorage.removeItem(key), HELP_HIDDEN_KEY);
});

test('shows contextual help on CRUD, report, and dashboard pages', async ({
    page,
}) => {
    test.setTimeout(120000);

    for (const entry of HELP_PAGES) {
        await openHelp(
            page,
            entry.path,
            entry.slug,
            'expectedHref' in entry ? entry.expectedHref : undefined,
        );
        await page.keyboard.press('Escape');
        await expect(page.getByTestId(HELP_PANEL)).toBeHidden();
    }
});

test('help panel is full screen on mobile 390', async ({ page }) => {
    test.setTimeout(60000);

    await page.setViewportSize({ width: 390, height: 844 });
    await openHelp(page, '/products', 'products');

    const box = await page.getByTestId(HELP_PANEL).boundingBox();

    expect(box).not.toBeNull();
    expect(box?.width ?? 0).toBeGreaterThanOrEqual(380);
});

test('hides help button after the user chooses to hide it', async ({
    page,
}) => {
    test.setTimeout(60000);

    await page.goto('/products');
    const button = page.getByTestId(HELP_BUTTON);
    await expect(button).toBeVisible({ timeout: 30000 });

    await button.click();
    await page.getByTestId('page-help-hide').click();

    await expect(page.getByTestId(HELP_PANEL)).toBeHidden();
    await expect(page.getByTestId(HELP_BUTTON)).toHaveCount(0);

    await page.reload();
    await expect(page.getByTestId(HELP_BUTTON)).toHaveCount(0);
});

test('hides help button when contextual help is disabled in admin settings', async ({
    page,
}) => {
    test.setTimeout(60000);

    await page.goto('/products');
    await expect(page.getByTestId(HELP_BUTTON)).toBeVisible({
        timeout: 30000,
    });

    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    const headers = {
        Authorization: `Bearer ${token ?? ''}`,
        Accept: 'application/json',
    };

    try {
        expect(token).toBeTruthy();

        const disableResponse = await page.request.put('/api/admin-settings', {
            headers,
            data: { contextual_help_enabled: '0' },
        });
        expect(disableResponse.ok()).toBeTruthy();

        const reloadMe = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/api/me' &&
                response.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.reload();
        const meResponse = await reloadMe;
        await expectResponseOk(meResponse);
        const me = (await meResponse.json()) as {
            contextualHelpEnabled?: boolean;
        };
        expect(me.contextualHelpEnabled).toBe(false);

        await expect(page.getByTestId(HELP_BUTTON)).toHaveCount(0);
    } finally {
        const restoreResponse = await page.request.put('/api/admin-settings', {
            headers,
            data: { contextual_help_enabled: '1' },
        });
        expect(restoreResponse.ok()).toBeTruthy();

        const restoredMeResponse = await page.request.get('/api/me', {
            headers,
        });
        expect(restoredMeResponse.ok()).toBeTruthy();
        const restoredMe = (await restoredMeResponse.json()) as {
            contextualHelpEnabled?: boolean;
        };
        expect(restoredMe.contextualHelpEnabled).toBe(true);
    }
});

test('guide cross-links navigate inside SPA and external links open safely', async ({
    page,
}) => {
    test.setTimeout(60000);

    const initialGuide = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname ===
                '/api/user-guide/aging-dashboard' &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );
    await page.goto('/user-guide?slug=aging-dashboard');
    await expectResponseOk(await initialGuide);

    const crossLink = page
        .locator(
            'article a[href="/user-guide?slug=accounts-receivable#penerimaan-piutang"]',
        )
        .first();
    await expect(crossLink).toBeVisible({ timeout: 30000 });
    await crossLink.scrollIntoViewIfNeeded();

    const targetGuide = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname ===
                '/api/user-guide/accounts-receivable' &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );
    await crossLink.click();
    await expectResponseOk(await targetGuide);

    await expect(page).toHaveURL(
        /\/user-guide\?slug=accounts-receivable#penerimaan-piutang$/,
    );

    const heading = page.locator('article h2#penerimaan-piutang');
    await expect(heading).toBeVisible({ timeout: 30000 });
    await expect
        .poll(async () => {
            const box = await heading.boundingBox();
            return Boolean(box && box.y >= 40 && box.y <= 200);
        })
        .toBe(true);

    const externalGuide = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/user-guide/pipeline' &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );
    await page.goto('/user-guide?slug=pipeline');
    await expectResponseOk(await externalGuide);

    const externalLink = page.locator(
        'article a[href="https://lucide.dev/icons/"]',
    );
    await expect(externalLink).toBeVisible({ timeout: 30000 });
    await expect(externalLink).toHaveAttribute('target', '_blank');
    await expect(externalLink).toHaveAttribute('rel', /noopener/);
});

/** Asisten dipalsukan penuh (tanpa LLM). Mengembalikan body pesan terkirim. */
async function mockAssistantForPageHelp(
    page: Page,
): Promise<Array<Record<string, unknown>>> {
    const conversationUlid = '01J0000000000000000000CNVH1';
    const messageUlid = '01J0000000000000000000ASNH1';
    const messageBodies: Array<Record<string, unknown>> = [];
    const conversation = {
        id: 1,
        ulid: conversationUlid,
        title: null,
        locale: 'id',
        page_context: null,
        last_message_at: null,
        content_purged_at: null,
        created_at: null,
    };
    const baseMessage = {
        finish_reason: null,
        error_code: null,
        tokens_in: null,
        tokens_out: null,
        tokens_estimated: false,
        created_at: null,
    };
    const answer = {
        ...baseMessage,
        id: 2,
        ulid: messageUlid,
        role: 'assistant',
        content: ASSISTANT_ANSWER,
        status: 'done',
    };

    await page.route('**/api/assistant/status', async (route) => {
        await route.fulfill({
            json: {
                enabled: true,
                mode: 'llm',
                supports_tools: true,
                quota: {
                    daily_budget_units: 0,
                    used_today: 0,
                    remaining: null,
                    exceeded: false,
                    installation_used_today: 0,
                },
                suggested_prompts: [],
            },
        });
    });
    await page.route('**/api/assistant/conversations', async (route) => {
        if (route.request().method() !== 'POST') {
            await route.fallback();

            return;
        }

        await route.fulfill({ status: 201, json: conversation });
    });
    await page.route(
        `**/api/assistant/conversations/${conversationUlid}`,
        async (route) => {
            await route.fulfill({
                json: { conversation, messages: [answer] },
            });
        },
    );
    await page.route(
        `**/api/assistant/conversations/${conversationUlid}/messages`,
        async (route) => {
            const body = route.request().postDataJSON() as Record<
                string,
                unknown
            >;
            messageBodies.push(body);

            await route.fulfill({
                status: 202,
                json: {
                    message_ulid: messageUlid,
                    conversation_ulid: conversationUlid,
                    user_message: {
                        ...baseMessage,
                        id: 1,
                        ulid: '01J0000000000000000000VSRH1',
                        role: 'user',
                        content: body.content,
                        status: 'done',
                    },
                    assistant_message: {
                        ...answer,
                        content: null,
                        status: 'queued',
                    },
                },
            });
        },
    );
    await page.route(
        `**/api/assistant/messages/${messageUlid}/stream*`,
        async (route) => {
            await route.fulfill({
                json: {
                    ...baseMessage,
                    message_ulid: messageUlid,
                    status: 'done',
                    content: ASSISTANT_ANSWER,
                    last_seq: 1,
                    events: [],
                    finished: true,
                },
            });
        },
    );

    return messageBodies;
}

test('asks the assistant about the current guide section', async ({ page }) => {
    test.setTimeout(60000);

    const messageBodies = await mockAssistantForPageHelp(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/reports/balance-sheet');

    // Tombol header tampil berarti drawer asisten sudah siap menerima event.
    await expect(page.getByTestId('assistant-drawer-trigger')).toBeVisible({
        timeout: 30000,
    });

    const helpButton = page.getByTestId(HELP_BUTTON);
    await expect(helpButton).toBeVisible();
    const helpBox = await helpButton.boundingBox();
    expect(helpBox?.width ?? 0).toBeGreaterThanOrEqual(44);
    expect(helpBox?.height ?? 0).toBeGreaterThanOrEqual(44);
    await helpButton.click();
    await expect(page.getByTestId(HELP_PANEL)).toBeVisible();

    const askButton = page.getByTestId('page-help-ask-ai');
    await expect(askButton).toBeVisible();
    const askBox = await askButton.boundingBox();
    expect(askBox?.height ?? 0).toBeGreaterThanOrEqual(44);
    await askButton.click();

    await expect(page.getByTestId(HELP_PANEL)).toBeHidden();
    await expect(page.getByTestId('assistant-drawer')).toBeVisible();
    await expect(page.getByTestId('assistant-message-list')).toContainText(
        ASSISTANT_ANSWER,
    );

    expect(messageBodies).toHaveLength(1);
    expect(messageBodies[0].content).toEqual(expect.stringMatching(/\S/));
    expect(messageBodies[0].page_context).toMatchObject({
        route: '/reports/balance-sheet',
        guide_slug: 'financial-reports',
        guide_section: 'laporan-neraca',
    });
});

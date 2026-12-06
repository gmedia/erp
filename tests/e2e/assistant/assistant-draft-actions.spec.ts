import {
    expect,
    test,
    type Page,
    type Request,
    type Route,
} from '@playwright/test';
import { DEFAULT_E2E_EMAIL, expectResponseOk, login } from '../helpers';

const LOCALE = 'id';
const CONVERSATION_ULID = '01J0000000000000000000CONV2';
const MESSAGE_ULID = '01J0000000000000000000ASST2';
const USER_MESSAGE_ULID = '01J0000000000000000000USER2';

const DRAFT_TITLE = 'Permintaan pembelian dari percakapan';
const DRAFT_NOTES = 'Catatan draf uji Asisten';
const LOAN_PURPOSE = 'Kunjungan klien uji draf';
const CARD_TESTID = 'assistant-draft-action-card';
const OPEN_BUTTON_TESTID = 'assistant-draft-open';
const QUOTA_WARNING_TESTID = 'assistant-quota-warning';
const PREFILL_BANNER_TESTID = 'assistant-draft-prefill-banner';
const DRAFT_STORAGE_PREFIX = 'assistant-draft-prefill:';

const OPEN_AND_REVIEW_LABEL = 'Buka Formulir & Tinjau';
const ASSISTANT_OPEN_LABEL = 'Tanya Asisten';
const PURCHASE_DIALOG_NAME = /Permintaan Pembelian/;

const PURCHASE_REQUEST_DRAFT = {
    type: 'purchase_request',
    title: DRAFT_TITLE,
    target_route: '/purchase-requests',
    prefill: {
        branch_id: null,
        department_id: null,
        required_date: null,
        priority: 'high',
        notes: DRAFT_NOTES,
        items: [],
    },
    summary_lines: ['Prioritas: Tinggi', 'Jumlah item: 0'],
    warnings: ['Cabang belum dipilih. Pilih cabang di formulir.'],
};

const VEHICLE_LOAN_DRAFT = {
    type: 'vehicle_loan',
    title: 'Permohonan kendaraan dinas dari percakapan',
    target_route: '/vehicle-loans/request',
    prefill: {
        vehicle_unit_id: null,
        start_at: '2099-01-15',
        end_at: '2099-01-16',
        purpose: LOAN_PURPOSE,
        destination: null,
        notes: null,
    },
    summary_lines: ['Tujuan: kunjungan klien'],
    warnings: ['Kendaraan belum dipilih. Pilih kendaraan di formulir.'],
};

const WRITE_ENDPOINTS = [
    '/api/purchase-requests',
    '/api/sales-quotations',
    '/api/sales-orders',
    '/api/vehicle-loans',
];

const SSE_RECONNECT_BODY = [
    'id: 1',
    'event: started',
    'data: {"seq":1,"message_ulid":"' + MESSAGE_ULID + '"}',
    '',
    'id: 2',
    'event: tool',
    'data: {"seq":2,"tool":"draft_purchase_request"}',
    '',
    'id: 3',
    'event: reconnect',
    'data: {"seq":3,"last_seq":3,"retry_after_ms":500,"finished":false}',
    '',
    '',
].join('\n');

const SSE_DONE_BODY = [
    'id: 3',
    'event: done',
    'data: {"message_ulid":"' +
        MESSAGE_ULID +
        '","status":"done","content":"Draf siap ditinjau.","finish_reason":"stop","error_code":null,"last_seq":3,"finished":true}',
    '',
    '',
].join('\n');

type DraftFixture = typeof PURCHASE_REQUEST_DRAFT | typeof VEHICLE_LOAN_DRAFT;

function assistantMessage(draft: DraftFixture | null) {
    return {
        id: 1,
        ulid: MESSAGE_ULID,
        role: 'assistant',
        content: 'Draf siap ditinjau.',
        status: 'done',
        finish_reason: 'stop',
        error_code: null,
        tokens_in: 10,
        tokens_out: 20,
        tokens_estimated: false,
        created_at: null,
        draft_actions: draft === null ? [] : [draft],
    };
}

function statusBody(overrides: { budgetWarning: boolean }) {
    return {
        enabled: true,
        mode: 'llm',
        supports_tools: true,
        quota: {
            daily_budget_units: 100,
            used_today: overrides.budgetWarning ? 80 : 10,
            remaining: overrides.budgetWarning ? 20 : 90,
            exceeded: false,
            installation_used_today: 0,
            budget_warning: overrides.budgetWarning,
            budget_utilization_percent: overrides.budgetWarning ? 80 : 10,
        },
        suggested_prompts: [],
    };
}

interface StreamCall {
    lastEventId: string | null;
    after: string | null;
}

interface MockAssistantApiResult {
    streamCalls: StreamCall[];
}

async function mockAssistantApi(
    page: Page,
    options: {
        sse: boolean;
        budgetWarning?: boolean;
        draft?: DraftFixture | null;
    },
): Promise<MockAssistantApiResult> {
    const draft =
        options.draft === undefined ? PURCHASE_REQUEST_DRAFT : options.draft;
    const streamCalls: StreamCall[] = [];

    await page.route('**/api/assistant/status', async (route: Route) => {
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(
                statusBody({ budgetWarning: options.budgetWarning ?? false }),
            ),
        });
    });

    await page.route('**/api/assistant/conversations', async (route: Route) => {
        if (route.request().method() === 'POST') {
            await route.fulfill({
                status: 201,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: 2,
                    ulid: CONVERSATION_ULID,
                    title: null,
                    locale: LOCALE,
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
        `**/api/assistant/conversations/${CONVERSATION_ULID}`,
        async (route: Route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    conversation: {
                        id: 2,
                        ulid: CONVERSATION_ULID,
                        title: null,
                        locale: LOCALE,
                        page_context: null,
                        last_message_at: null,
                        content_purged_at: null,
                        created_at: null,
                    },
                    messages: [
                        {
                            id: 2,
                            ulid: USER_MESSAGE_ULID,
                            role: 'user',
                            content: 'Buatkan draf permintaan pembelian',
                            status: 'done',
                            finish_reason: null,
                            error_code: null,
                            tokens_in: null,
                            tokens_out: null,
                            tokens_estimated: false,
                            created_at: null,
                        },
                        assistantMessage(draft),
                    ],
                }),
            });
        },
    );

    await page.route(
        `**/api/assistant/conversations/${CONVERSATION_ULID}/messages`,
        async (route: Route) => {
            await route.fulfill({
                status: 202,
                contentType: 'application/json',
                body: JSON.stringify({
                    message_ulid: MESSAGE_ULID,
                    conversation_ulid: CONVERSATION_ULID,
                    user_message: {
                        id: 2,
                        ulid: USER_MESSAGE_ULID,
                        role: 'user',
                        content: 'Buatkan draf permintaan pembelian',
                        status: 'done',
                        finish_reason: null,
                        error_code: null,
                        tokens_in: null,
                        tokens_out: null,
                        tokens_estimated: false,
                        created_at: null,
                    },
                    assistant_message: {
                        ...assistantMessage(false),
                        status: 'queued',
                        content: null,
                        finish_reason: null,
                        draft_actions: [],
                    },
                }),
            });
        },
    );

    await page.route(
        `**/api/assistant/messages/${MESSAGE_ULID}/stream*`,
        async (route: Route) => {
            const headers = route.request().headers();
            const wantsSse =
                headers['accept']?.includes('text/event-stream') ?? false;

            if (options.sse && wantsSse) {
                const url = new URL(route.request().url());
                streamCalls.push({
                    lastEventId: headers['last-event-id'] ?? null,
                    after: url.searchParams.get('after'),
                });
                await route.fulfill({
                    status: 200,
                    contentType: 'text/event-stream; charset=UTF-8',
                    headers: { 'Cache-Control': 'no-store' },
                    body:
                        streamCalls.length === 1
                            ? SSE_RECONNECT_BODY
                            : SSE_DONE_BODY,
                });

                return;
            }

            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                headers: { 'Retry-After': '1' },
                body: JSON.stringify({
                    message_ulid: MESSAGE_ULID,
                    status: 'done',
                    content: 'Draf siap ditinjau.',
                    finish_reason: 'stop',
                    error_code: null,
                    tokens_in: 10,
                    tokens_out: 20,
                    tokens_estimated: false,
                    last_seq: 3,
                    events: [
                        {
                            seq: 1,
                            type: 'started',
                            data: { message_ulid: MESSAGE_ULID },
                        },
                    ],
                    finished: true,
                }),
            });
        },
    );

    return {
        streamCalls,
    };
}

function trackWriteRequests(page: Page): Request[] {
    const writes: Request[] = [];

    page.on('request', (request) => {
        const method = request.method();
        const url = new URL(request.url());
        const isWrite = ['POST', 'PUT', 'PATCH', 'DELETE'].includes(method);
        const isBusinessWrite = WRITE_ENDPOINTS.some((endpoint) =>
            url.pathname.startsWith(endpoint),
        );

        if (isWrite && isBusinessWrite) {
            writes.push(request);
        }
    });

    return writes;
}

function trackPageErrors(page: Page): string[] {
    const errors: string[] = [];

    page.on('pageerror', (exception) => {
        errors.push(`pageerror: ${String(exception)}`);
    });
    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(`console: ${message.text()}`);
        }
    });

    return errors;
}

async function openAssistantAndSend(page: Page): Promise<void> {
    await page.getByRole('button', { name: ASSISTANT_OPEN_LABEL }).click();
    const drawer = page.getByTestId('assistant-drawer');
    await expect(drawer).toBeVisible();

    await drawer
        .getByTestId('assistant-chat-input')
        .fill('Buatkan draf permintaan pembelian');

    const created = page.waitForResponse(
        (response) =>
            response.url().endsWith('/api/assistant/conversations') &&
            response.request().method() === 'POST',
    );
    const send = page.waitForResponse(
        (response) =>
            response.url().includes('/messages') &&
            response.request().method() === 'POST',
    );
    await drawer.getByTestId('assistant-send').click();
    await expectResponseOk(await created);
    await expectResponseOk(await send);
}

test.describe('Kartu draf Asisten AI (F2)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript((locale: string) => {
            window.localStorage.setItem('app_locale', locale);
        }, LOCALE);
    });

    test('SSE: 2 koneksi (reconnect after=3, last-event-id 3), done memuat ulang percakapan, kartu tampil', async ({
        page,
    }) => {
        await login(page, DEFAULT_E2E_EMAIL);
        const mock = await mockAssistantApi(page, { sse: true });
        let conversationGets = 0;
        page.on('request', (request) => {
            if (
                request.method() === 'GET' &&
                new URL(request.url()).pathname ===
                    `/api/assistant/conversations/${CONVERSATION_ULID}`
            ) {
                conversationGets += 1;
            }
        });

        await page.goto('/dashboard');
        await openAssistantAndSend(page);

        const drawer = page.getByTestId('assistant-drawer');
        const card = drawer.getByTestId(CARD_TESTID);
        await expect(card).toBeVisible();
        await expect(card).toContainText(DRAFT_TITLE);
        await expect(card.getByTestId(OPEN_BUTTON_TESTID)).toHaveText(
            OPEN_AND_REVIEW_LABEL,
        );

        await expect.poll(() => mock.streamCalls.length).toBe(2);
        expect(mock.streamCalls[0]).toEqual({
            lastEventId: null,
            after: '0',
        });
        expect(mock.streamCalls[1]).toEqual({
            lastEventId: '3',
            after: '3',
        });
        await expect.poll(() => conversationGets).toBeGreaterThanOrEqual(1);
    });

    test('fallback JSON: stream non-SSE tetap menampilkan kartu draf', async ({
        page,
    }) => {
        await login(page, DEFAULT_E2E_EMAIL);
        await mockAssistantApi(page, { sse: false });

        await page.goto('/dashboard');
        await openAssistantAndSend(page);

        const card = page
            .getByTestId('assistant-drawer')
            .getByTestId(CARD_TESTID);
        await expect(card).toBeVisible();
        await expect(card).toContainText(DRAFT_TITLE);
        await expect(card).toContainText(
            'Cabang belum dipilih. Pilih cabang di formulir.',
        );
    });

    test('kartu menampilkan summary, peringatan, dan tombol; tanpa auto-write ke modul bisnis', async ({
        page,
    }) => {
        await login(page, DEFAULT_E2E_EMAIL);
        await mockAssistantApi(page, { sse: true, budgetWarning: true });
        const writes = trackWriteRequests(page);

        await page.goto('/dashboard');
        await openAssistantAndSend(page);

        const drawer = page.getByTestId('assistant-drawer');
        const card = drawer.getByTestId(CARD_TESTID);
        await expect(card).toBeVisible();
        await expect(card).toContainText(DRAFT_TITLE);
        await expect(card).toContainText('Prioritas: Tinggi');
        await expect(card).toContainText(
            'Cabang belum dipilih. Pilih cabang di formulir.',
        );
        await expect(
            card.getByRole('button', { name: OPEN_AND_REVIEW_LABEL }),
        ).toBeVisible();

        await expect(drawer.getByTestId(QUOTA_WARNING_TESTID)).toContainText(
            '80%',
        );

        expect(
            writes,
            'draf tidak boleh menulis ke modul bisnis secara otomatis',
        ).toHaveLength(0);
    });

    test('purchase request: klik tombol membuka dialog ter-prefill, banner tampil, reload tidak membuka ulang draf', async ({
        page,
    }) => {
        await login(page, DEFAULT_E2E_EMAIL);
        await mockAssistantApi(page, { sse: true });
        const errors = trackPageErrors(page);

        await page.goto('/dashboard');
        await openAssistantAndSend(page);

        const drawer = page.getByTestId('assistant-drawer');
        await expect(drawer.getByTestId(CARD_TESTID)).toBeVisible();
        await drawer.getByTestId(OPEN_BUTTON_TESTID).click();

        await expect(page).toHaveURL(/\/purchase-requests$/);

        const dialog = page.getByRole('dialog', { name: PURCHASE_DIALOG_NAME });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId(PREFILL_BANNER_TESTID)).toBeVisible();
        await expect(dialog.getByTestId(PREFILL_BANNER_TESTID)).toContainText(
            'Diisi dari draf Asisten AI',
        );
        await expect(
            dialog.getByLabel('Catatan', { exact: false }),
        ).toHaveValue(DRAFT_NOTES);

        expect(
            await page.evaluate(
                (key: string) => window.sessionStorage.getItem(key),
                `${DRAFT_STORAGE_PREFIX}purchase_request`,
            ),
        ).toBeNull();

        await page.reload();
        await expect(page.getByRole('heading').first()).toBeVisible();
        await expect(
            page.getByRole('dialog', { name: PURCHASE_DIALOG_NAME }),
        ).toHaveCount(0);
        await expect(page.getByTestId(PREFILL_BANNER_TESTID)).toHaveCount(0);

        expect(errors, errors.join('\n')).toHaveLength(0);
    });

    test('vehicle loan: kartu draf -> klik tombol -> navigasi SPA mengisi form; reload tidak memutar ulang', async ({
        page,
    }) => {
        await login(page, DEFAULT_E2E_EMAIL);
        await mockAssistantApi(page, {
            sse: true,
            draft: VEHICLE_LOAN_DRAFT,
        });

        await page.goto('/dashboard');
        await openAssistantAndSend(page);

        const drawer = page.getByTestId('assistant-drawer');
        await expect(drawer.getByTestId(CARD_TESTID)).toBeVisible();
        await drawer.getByTestId(OPEN_BUTTON_TESTID).click();

        await expect(page).toHaveURL(/\/vehicle-loans\/request$/);
        await expect(page.getByTestId(PREFILL_BANNER_TESTID)).toBeVisible();
        await expect(page.locator('#purpose')).toHaveValue(LOAN_PURPOSE);

        await page.reload();
        await expect(page.getByTestId(PREFILL_BANNER_TESTID)).toHaveCount(0);
        await expect(page.locator('#purpose')).toHaveValue('');
    });

    test('same-route: di /purchase-requests, klik tombol drawer langsung membuka dialog ter-prefill', async ({
        page,
    }) => {
        await login(page, DEFAULT_E2E_EMAIL);
        await mockAssistantApi(page, { sse: true });

        await page.goto('/purchase-requests');
        await expect(page.getByRole('heading').first()).toBeVisible();
        await expect(
            page.getByRole('dialog', { name: PURCHASE_DIALOG_NAME }),
        ).toHaveCount(0);

        await openAssistantAndSend(page);

        const drawer = page.getByTestId('assistant-drawer');
        await expect(drawer.getByTestId(CARD_TESTID)).toBeVisible();
        await drawer.getByTestId(OPEN_BUTTON_TESTID).click();

        const dialog = page.getByRole('dialog', { name: PURCHASE_DIALOG_NAME });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId(PREFILL_BANNER_TESTID)).toBeVisible();
        await expect(
            dialog.getByLabel('Catatan', { exact: false }),
        ).toHaveValue(DRAFT_NOTES);
    });
});

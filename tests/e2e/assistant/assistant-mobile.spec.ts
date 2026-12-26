import { expect, test, type Page, type Route } from '@playwright/test';
import { login } from '../helpers';

const CONV_ONE = '01JMOBILE0000000000000C001';
const CONV_TWO = '01JMOBILE0000000000000C002';
const REPLY_MESSAGE_ULID = '01JMOBILE0000000000000A999';

const LONG_PROMPTS = [
    {
        key: 'month_end_long',
        category: 'finance',
        label: 'Bagaimana cara menutup buku akhir bulan dan memeriksa jurnal yang masih berstatus draf?',
    },
    {
        key: 'stock_long',
        category: 'inventory',
        label: 'Jelaskan langkah menelusuri selisih stok opname antar gudang pada cabang saya',
    },
    {
        key: 'approval_long',
        category: 'approvals',
        label: 'Siapa saja yang masih menunda persetujuan permintaan pembelian minggu ini?',
    },
];

interface MockMessage {
    id: number;
    ulid: string;
    role: 'user' | 'assistant';
    content: string | null;
    status: string;
    finish_reason: string | null;
    error_code: string | null;
    tokens_in: number | null;
    tokens_out: number | null;
    tokens_estimated: boolean;
    created_at: string | null;
    draft_actions: unknown[];
}

interface MockConversation {
    id: number;
    ulid: string;
    title: string | null;
    locale: string;
    page_context: null;
    last_message_at: string | null;
    content_purged_at: null;
    created_at: string;
}

interface MockOptions {
    prompts?: typeof LONG_PROMPTS;
    conversations?: MockConversation[];
    messagesByConversation?: Record<string, MockMessage[]>;
    tableMarkdownReply?: string;
}

function makeConversation(
    id: number,
    ulid: string,
    title: string,
): MockConversation {
    return {
        id,
        ulid,
        title,
        locale: 'id',
        page_context: null,
        last_message_at: '2026-12-20T09:00:00Z',
        content_purged_at: null,
        created_at: '2026-12-20T09:00:00Z',
    };
}

function makeMessage(
    id: number,
    ulid: string,
    role: 'user' | 'assistant',
    content: string,
): MockMessage {
    return {
        id,
        ulid,
        role,
        content,
        status: 'done',
        finish_reason: 'stop',
        error_code: null,
        tokens_in: 10,
        tokens_out: 20,
        tokens_estimated: false,
        created_at: '2026-12-20T09:00:00Z',
        draft_actions: [],
    };
}

function statusBody(prompts: typeof LONG_PROMPTS) {
    return {
        enabled: true,
        mode: 'llm',
        supports_tools: true,
        quota: {
            daily_budget_units: 10000,
            used_today: 100,
            remaining: 9900,
            exceeded: false,
            installation_used_today: 100,
            budget_warning: false,
            budget_utilization_percent: 1,
        },
        suggested_prompts: prompts,
    };
}

function usageBody() {
    return {
        range: { from: '2026-11-20', to: '2026-12-20', days: 30 },
        totals: {
            requests: 42,
            tokens_in: 12000,
            tokens_out: 3400,
            active_users: 3,
            estimated_cost: 12500,
        },
        daily: Array.from({ length: 10 }, (_, index) => ({
            date: `2026-12-${String(10 + index).padStart(2, '0')}`,
            requests: 4,
            tokens_in: 1200,
            tokens_out: 340,
            estimated_cost: 1250,
        })),
        tools: [
            {
                tool: 'report_balance_sheet_summary_tool',
                total: 12,
                ok: 10,
                denied: 1,
                error: 1,
                avg_duration_ms: 120,
            },
        ],
        pricing: { input_per_million: 1000, output_per_million: 2000 },
    };
}

async function mockAssistantMobileApi(
    page: Page,
    options: MockOptions = {},
): Promise<void> {
    const prompts = options.prompts ?? LONG_PROMPTS;
    const conversations: MockConversation[] = options.conversations
        ? [...options.conversations]
        : [];
    const messagesByConversation: Record<string, MockMessage[]> =
        options.messagesByConversation ?? {};
    let nextId = 1000;

    await page.route('**/api/assistant/status', async (route: Route) => {
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(statusBody(prompts)),
        });
    });

    await page.route('**/api/assistant/admin/usage*', async (route: Route) => {
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(usageBody()),
        });
    });

    await page.route(
        '**/api/assistant/conversations**',
        async (route: Route) => {
            const request = route.request();
            const method = request.method();
            const url = new URL(request.url());
            const pathname = url.pathname;
            const detailMatch = pathname.match(
                /\/api\/assistant\/conversations\/([^/]+)$/,
            );
            const messagesMatch = pathname.match(
                /\/api\/assistant\/conversations\/([^/]+)\/messages$/,
            );

            if (messagesMatch && method === 'POST') {
                const ulid = messagesMatch[1];
                const body = request.postDataJSON() as {
                    content?: string;
                };
                const replyContent =
                    options.tableMarkdownReply ??
                    'Jawaban baru dari asisten yang cukup panjang untuk memastikan area pesan tetap menggulir ke bagian paling bawah.';
                const userMessage = makeMessage(
                    ++nextId,
                    `01JMOBILE0000000000000U${String(nextId).slice(-3)}`,
                    'user',
                    body.content ?? 'Pertanyaan uji',
                );
                const assistantMessage = makeMessage(
                    ++nextId,
                    REPLY_MESSAGE_ULID,
                    'assistant',
                    replyContent,
                );
                const list = messagesByConversation[ulid] ?? [];
                messagesByConversation[ulid] = [
                    ...list,
                    userMessage,
                    assistantMessage,
                ];
                await route.fulfill({
                    status: 202,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        message_ulid: REPLY_MESSAGE_ULID,
                        conversation_ulid: ulid,
                        user_message: userMessage,
                        assistant_message: {
                            ...assistantMessage,
                            status: 'queued',
                            content: null,
                            finish_reason: null,
                        },
                    }),
                });
                return;
            }

            if (detailMatch && method === 'GET') {
                const ulid = detailMatch[1];
                const conversation = conversations.find(
                    (item) => item.ulid === ulid,
                );
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        conversation: conversation ?? null,
                        messages: messagesByConversation[ulid] ?? [],
                    }),
                });
                return;
            }

            if (detailMatch && method === 'DELETE') {
                const index = conversations.findIndex(
                    (item) => item.ulid === detailMatch[1],
                );
                if (index >= 0) {
                    conversations.splice(index, 1);
                }
                await route.fulfill({
                    status: 204,
                    body: '',
                });
                return;
            }

            if (pathname.endsWith('/api/assistant/conversations')) {
                if (method === 'POST') {
                    nextId += 1;
                    const created = makeConversation(
                        nextId,
                        `01JMOBILE0000000000000N${String(nextId).slice(-3)}`,
                        'Percakapan baru',
                    );
                    conversations.unshift(created);
                    await route.fulfill({
                        status: 201,
                        contentType: 'application/json',
                        body: JSON.stringify(created),
                    });
                    return;
                }

                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        data: conversations,
                        meta: {
                            current_page: 1,
                            last_page: 1,
                            total: conversations.length,
                        },
                    }),
                });
                return;
            }

            await route.fallback();
        },
    );

    await page.route(
        '**/api/assistant/messages/**/stream*',
        async (route: Route) => {
            const replyContent =
                options.tableMarkdownReply ??
                'Jawaban baru dari asisten yang cukup panjang untuk memastikan area pesan tetap menggulir ke bagian paling bawah.';
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                headers: { 'Retry-After': '1' },
                body: JSON.stringify({
                    message_ulid: REPLY_MESSAGE_ULID,
                    status: 'done',
                    content: replyContent,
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

async function expectNoPageHorizontalOverflow(page: Page): Promise<void> {
    const sizes = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth,
    }));
    expect(sizes.scrollWidth).toBeLessThanOrEqual(sizes.clientWidth + 1);
}

for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 740 },
]) {
    test.describe(`Asisten mobile ${viewport.width}x${viewport.height} (#2131)`, () => {
        test.use({ viewport, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() => {
                localStorage.setItem('app_locale', 'id');
            });
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test('chip saran kalimat panjang membungkus teks, target sentuh 44px, dan tab penggunaan tidak overflow', async ({
            page,
        }) => {
            await mockAssistantMobileApi(page, {
                conversations: [
                    makeConversation(1, CONV_ONE, 'Diskusi tutup buku'),
                    makeConversation(2, CONV_TWO, 'Stok gudang pusat'),
                ],
            });
            await page.goto('/assistant');

            const suggestions = page.getByTestId('assistant-suggestions');
            await expect(suggestions).toBeVisible();
            const chips = suggestions.getByRole('button');
            await expect(chips).toHaveCount(LONG_PROMPTS.length);

            for (let index = 0; index < LONG_PROMPTS.length; index += 1) {
                const box = await chips.nth(index).boundingBox();
                expect(box).not.toBeNull();
                expect(box!.width).toBeLessThanOrEqual(viewport.width);
                expect(box!.height).toBeGreaterThanOrEqual(43);
            }

            const historyButtonBox = await page
                .getByTestId('assistant-mobile-history')
                .boundingBox();
            expect(historyButtonBox?.height ?? 0).toBeGreaterThanOrEqual(43);

            const mobileNewBox = await page
                .getByTestId('assistant-mobile-new-conversation')
                .boundingBox();
            expect(mobileNewBox?.width ?? 0).toBeGreaterThanOrEqual(43);
            expect(mobileNewBox?.height ?? 0).toBeGreaterThanOrEqual(43);

            const triggerBox = await page
                .getByTestId('assistant-drawer-trigger')
                .boundingBox();
            expect(triggerBox?.height ?? 0).toBeGreaterThanOrEqual(43);

            await expect(
                page.getByTestId('assistant-new-conversation'),
            ).toBeHidden();

            const sendBox = await page
                .getByTestId('assistant-send')
                .boundingBox();
            expect(sendBox?.height ?? 0).toBeGreaterThanOrEqual(43);

            await expectNoPageHorizontalOverflow(page);

            await page.getByTestId('assistant-tab-usage').click();
            await expect(page.getByTestId('assistant-usage')).toBeVisible();
            await expectNoPageHorizontalOverflow(page);
        });

        test('tombol Riwayat membuka Sheet, pilih percakapan menutup Sheet, dan composer di dalam viewport', async ({
            page,
        }) => {
            const firstTitle =
                'Percakapan tentang jurnal penyesuaian akhir bulan';
            await mockAssistantMobileApi(page, {
                conversations: [
                    makeConversation(1, CONV_ONE, firstTitle),
                    makeConversation(2, CONV_TWO, 'Diskusi persediaan barang'),
                ],
                messagesByConversation: {
                    [CONV_ONE]: [
                        makeMessage(
                            1,
                            '01JMOBILE0000000000000M001',
                            'user',
                            'Halo',
                        ),
                        makeMessage(
                            2,
                            '01JMOBILE0000000000000M002',
                            'assistant',
                            'Pesan balasan awal percakapan pertama.',
                        ),
                    ],
                },
            });
            await page.goto('/assistant');
            await expect(
                page.getByTestId('assistant-suggestions'),
            ).toBeVisible();

            await page.getByTestId('assistant-mobile-history').click();
            const sheet = page.getByTestId('assistant-mobile-history-sheet');
            await expect(sheet).toBeVisible();

            await sheet
                .getByRole('button', { name: new RegExp(firstTitle) })
                .click();

            await expect(sheet).toBeHidden();
            await expect(
                page.getByTestId('assistant-message-assistant'),
            ).toContainText('Pesan balasan awal');

            for (const testId of ['assistant-chat-input', 'assistant-send']) {
                const box = await page.getByTestId(testId).boundingBox();
                expect(box).not.toBeNull();
                expect(box!.y).toBeGreaterThanOrEqual(0);
                expect(box!.y + box!.height).toBeLessThanOrEqual(
                    viewport.height + 1,
                );
            }

            const pageOverflow = await page.evaluate(
                () =>
                    document.documentElement.scrollHeight - window.innerHeight,
            );
            expect(pageOverflow).toBeLessThanOrEqual(2);
        });

        test('auto-scroll menggulir Radix viewport ke bawah saat percakapan dimuat dan balasan selesai', async ({
            page,
        }) => {
            const seededMessages: MockMessage[] = [];
            for (let index = 0; index < 30; index += 1) {
                const isUser = index % 2 === 0;
                seededMessages.push(
                    makeMessage(
                        index + 1,
                        `01JMOBILE0000000000000S${String(index).padStart(3, '0')}`,
                        isUser ? 'user' : 'assistant',
                        `Pesan ke-${index + 1}: ${'Ringkasan transaksi operasional yang panjang. '.repeat(6)}`,
                    ),
                );
            }

            await mockAssistantMobileApi(page, {
                conversations: [
                    makeConversation(1, CONV_ONE, 'Riwayat panjang'),
                ],
                messagesByConversation: { [CONV_ONE]: seededMessages },
            });
            await page.goto('/assistant');
            await expect(
                page.getByTestId('assistant-suggestions'),
            ).toBeVisible();

            await page.getByTestId('assistant-mobile-history').click();
            const sheet = page.getByTestId('assistant-mobile-history-sheet');
            await sheet
                .getByRole('button', { name: /Riwayat panjang/ })
                .click();
            await expect(sheet).toBeHidden();

            const viewportLocator = page
                .getByTestId('assistant-llm-panel')
                .locator('[data-slot="scroll-area-viewport"]');
            await expect(viewportLocator).toBeVisible();

            await expect
                .poll(
                    () =>
                        viewportLocator.evaluate((el) => {
                            const dist =
                                el.scrollHeight -
                                el.scrollTop -
                                el.clientHeight;
                            const overflow =
                                el.scrollHeight > el.clientHeight + 200;
                            if (overflow && Math.abs(dist) < 24) {
                                return { ok: true };
                            }
                            return {
                                ok: false,
                                scrollHeight: el.scrollHeight,
                                clientHeight: el.clientHeight,
                                scrollTop: Math.round(el.scrollTop),
                                dist: Math.round(dist),
                                overflowY: getComputedStyle(el).overflowY,
                                elRectH: Math.round(
                                    el.getBoundingClientRect().height,
                                ),
                                parentClass:
                                    el.parentElement?.className ?? null,
                                parentClientH:
                                    el.parentElement?.clientHeight ?? -1,
                                grandClass:
                                    el.parentElement?.parentElement
                                        ?.className ?? null,
                                grandClientH:
                                    el.parentElement?.parentElement
                                        ?.clientHeight ?? -1,
                                childH:
                                    (
                                        el.firstElementChild as HTMLElement | null
                                    )?.getBoundingClientRect().height ?? -1,
                            };
                        }),
                    { timeout: 8000 },
                )
                .toEqual({ ok: true });

            await viewportLocator.evaluate((el) => {
                el.scrollTop = 0;
            });
            await expect
                .poll(() => viewportLocator.evaluate((el) => el.scrollTop < 10))
                .toBe(true);

            await page
                .getByTestId('assistant-chat-input')
                .fill('Berikan ringkasan transaksi terbaru');
            await page.getByTestId('assistant-send').click();

            await expect(
                page.getByTestId('assistant-message-assistant').last(),
            ).toContainText('Jawaban baru dari asisten');
            await expect
                .poll(
                    () =>
                        viewportLocator.evaluate((el) => {
                            const dist =
                                el.scrollHeight -
                                el.scrollTop -
                                el.clientHeight;
                            const overflow =
                                el.scrollHeight > el.clientHeight + 200;
                            if (overflow && Math.abs(dist) < 24) {
                                return { ok: true };
                            }
                            return {
                                ok: false,
                                scrollHeight: el.scrollHeight,
                                clientHeight: el.clientHeight,
                                scrollTop: Math.round(el.scrollTop),
                                dist: Math.round(dist),
                                overflowY: getComputedStyle(el).overflowY,
                                elRectH: Math.round(
                                    el.getBoundingClientRect().height,
                                ),
                                parentClass:
                                    el.parentElement?.className ?? null,
                                parentClientH:
                                    el.parentElement?.clientHeight ?? -1,
                                grandClass:
                                    el.parentElement?.parentElement
                                        ?.className ?? null,
                                grandClientH:
                                    el.parentElement?.parentElement
                                        ?.clientHeight ?? -1,
                                childH:
                                    (
                                        el.firstElementChild as HTMLElement | null
                                    )?.getBoundingClientRect().height ?? -1,
                            };
                        }),
                    { timeout: 8000 },
                )
                .toEqual({ ok: true });
        });

        test('tabel markdown lebar menggulir di dalam bubble dan halaman tetap tanpa overflow horizontal', async ({
            page,
        }) => {
            const tableMarkdown = [
                'Berikut perbandingan anggaran dan realisasi antar departemen:',
                '',
                '| Departemen | Anggaran | Realisasi | Selisih | Persentase | Catatan Penjelasan Tambahan |',
                '| --- | --- | --- | --- | --- | --- |',
                '| Operasional & Logistik Nasional | 125.000.000 | 119.500.000 | 5.500.000 | 95,6% | Realisasi masih sesuai batas anggaran bulanan |',
                '| Pemasaran & Pengembangan Produk | 85.000.000 | 79.250.000 | 5.750.000 | 93,2% | Efisiensi belanja kampanye digital |',
            ].join('\n');

            await mockAssistantMobileApi(page, {
                conversations: [
                    makeConversation(1, CONV_ONE, 'Laporan anggaran'),
                ],
                messagesByConversation: {
                    [CONV_ONE]: [
                        makeMessage(
                            1,
                            '01JMOBILE0000000000000T001',
                            'assistant',
                            tableMarkdown,
                        ),
                    ],
                },
            });
            await page.goto('/assistant');
            await expect(
                page.getByTestId('assistant-suggestions'),
            ).toBeVisible();

            await page.getByTestId('assistant-mobile-history').click();
            const sheet = page.getByTestId('assistant-mobile-history-sheet');
            await sheet
                .getByRole('button', { name: /Laporan anggaran/ })
                .click();
            await expect(sheet).toBeHidden();

            const table = page
                .getByTestId('assistant-message-assistant')
                .locator('table')
                .first();
            await expect(table).toBeVisible();

            const metrics = await table.evaluate((el) => {
                const wrapper = el.parentElement as HTMLElement;
                const wrapperRect = wrapper.getBoundingClientRect();
                return {
                    wrapperWidth: wrapperRect.width,
                    wrapperRight: wrapperRect.right,
                    wrapperClientWidth: wrapper.clientWidth,
                    wrapperScrollWidth: wrapper.scrollWidth,
                    windowWidth: window.innerWidth,
                };
            });

            expect(metrics.wrapperRight).toBeLessThanOrEqual(
                metrics.windowWidth + 1,
            );
            expect(metrics.wrapperWidth).toBeLessThanOrEqual(viewport.width);
            expect(metrics.wrapperScrollWidth).toBeGreaterThan(
                metrics.wrapperClientWidth,
            );
            await expectNoPageHorizontalOverflow(page);
        });
    });
}

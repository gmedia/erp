import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const MOBILE_VIEWPORT = { width: 390, height: 844 };

type ReportCase = {
    name: string;
    route: string;
    apiPath: string;
};

const REPORT_CASES: ReportCase[] = [
    {
        name: 'Buku Besar',
        route: '/reports/general-ledger',
        apiPath: '/api/reports/general-ledger',
    },
    {
        name: 'Neraca Saldo Rinci',
        route: '/reports/trial-balance-detailed',
        apiPath: '/api/reports/trial-balance-detailed',
    },
    {
        name: 'Selisih Anggaran',
        route: '/reports/budget-variance',
        apiPath: '/api/reports/budget-variance',
    },
];

function tableContainer(page: Page) {
    return page.locator('[data-slot="table-container"]').first();
}

function tableScroller(page: Page) {
    return tableContainer(page).locator(':scope > div').first();
}

async function openReport(page: Page, report: ReportCase) {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') ===
                report.apiPath,
        { timeout: 30000 },
    );
    await page.goto(report.route);
    await responsePromise;
    await page.waitForFunction(
        () => {
            const cell = document.querySelector('tbody tr td');
            return Boolean(cell && (cell.textContent ?? '').trim().length > 0);
        },
        { timeout: 20000 },
    );
}

async function scrollTableToEnd(page: Page) {
    const scroller = tableScroller(page);
    await scroller.evaluate((element: HTMLElement) => {
        element.scrollLeft = element.scrollWidth;
    });
    await expect
        .poll(async () => scroller.evaluate((element) => element.scrollLeft))
        .toBeGreaterThan(0);
}

async function expectIdentityVisible(page: Page) {
    const metrics = await tableContainer(page).evaluate((container) => {
        const scroller = container.querySelector(':scope > div');
        const cell = container.querySelector(
            'tbody tr td[data-sticky-column="identity"]',
        );
        const header = container.querySelector(
            'thead th[data-sticky-column="identity"]',
        );
        if (!scroller || !cell || !header) return null;
        const cellRect = cell.getBoundingClientRect();
        const headerRect = header.getBoundingClientRect();
        const contentRect = (
            cell.querySelector(':scope > div') ?? cell
        ).getBoundingClientRect();
        const scrollerRect = scroller.getBoundingClientRect();
        const headerPoint = document.elementFromPoint(
            headerRect.left + headerRect.width / 2,
            headerRect.top + headerRect.height / 2,
        );

        return {
            position: getComputedStyle(cell).position,
            left: cellRect.left,
            right: cellRect.right,
            contentWidth: contentRect.width,
            headerLeft: headerRect.left,
            headerRight: headerRect.right,
            headerText: (header.textContent ?? '').trim(),
            headerOnTop: Boolean(
                headerPoint &&
                (headerPoint === header || header.contains(headerPoint)),
            ),
            scrollerLeft: scrollerRect.left,
            scrollerRight: scrollerRect.right,
            viewport: document.documentElement.clientWidth,
        };
    });

    expect(metrics).not.toBeNull();
    if (!metrics) return;
    expect(metrics.position).toBe('sticky');
    expect(metrics.left).toBeGreaterThanOrEqual(metrics.scrollerLeft - 1);
    expect(metrics.right).toBeLessThanOrEqual(metrics.scrollerRight + 1);
    expect(metrics.contentWidth).toBeLessThanOrEqual(
        metrics.viewport * 0.4 + 2,
    );
    expect(metrics.headerText.length).toBeGreaterThan(0);
    expect(metrics.headerLeft).toBeGreaterThanOrEqual(metrics.scrollerLeft - 1);
    expect(metrics.headerRight).toBeLessThanOrEqual(metrics.scrollerRight + 1);
    expect(metrics.headerOnTop).toBe(true);
}

async function expectStickyHeader(page: Page) {
    const scroller = tableScroller(page);
    await scroller.evaluate((element: HTMLElement) => {
        element.scrollTop = element.scrollHeight;
    });
    const metrics = await tableContainer(page).evaluate((container) => {
        const scrollElement = container.querySelector(':scope > div');
        const head = container.querySelector('thead th');
        if (!scrollElement || !head) return null;
        const headRect = head.getBoundingClientRect();
        const scrollRect = scrollElement.getBoundingClientRect();

        return {
            position: getComputedStyle(head).position,
            headTop: headRect.top,
            headBottom: headRect.bottom,
            scrollerTop: scrollRect.top,
            scrollerBottom: scrollRect.bottom,
        };
    });

    expect(metrics).not.toBeNull();
    if (!metrics) return;
    expect(metrics.position).toBe('sticky');
    expect(Math.abs(metrics.headTop - metrics.scrollerTop)).toBeLessThanOrEqual(
        1,
    );
    expect(metrics.headBottom).toBeLessThanOrEqual(metrics.scrollerBottom + 1);
}

async function expectTotalsVisible(page: Page) {
    const summary = page.getByTestId('report-summary-mobile');
    await expect(summary).toBeVisible();
    await expect(summary).toContainText('Total');
    await expect(summary).toContainText(/Rp/);

    const metrics = await summary.evaluate((element) => {
        const rect = element.getBoundingClientRect();

        return {
            top: rect.top,
            bottom: rect.bottom,
            viewportHeight: document.documentElement.clientHeight,
        };
    });

    expect(metrics.top).toBeGreaterThanOrEqual(0);
    expect(metrics.bottom).toBeLessThanOrEqual(metrics.viewportHeight);
}

async function expectSummaryLabelsMatchHeaders(page: Page) {
    const summary = page.getByTestId('report-summary-mobile');
    await expect(summary).toBeVisible();

    const labels = await summary.evaluate((element) => {
        return [...element.querySelectorAll(':scope > span')]
            .map((span) =>
                (
                    span.querySelector(':scope > span.text-muted-foreground')
                        ?.textContent ?? ''
                ).trim(),
            )
            .filter((text) => text.length > 0);
    });
    const headers = (
        await page
            .locator('[data-slot="table-container"] thead th')
            .allTextContents()
    ).map((text) => text.trim());

    expect(labels.length).toBeGreaterThan(0);
    for (const label of labels) {
        expect(
            headers,
            `label ringkasan "${label}" harus sama dengan judul kolom`,
        ).toContain(label);
    }

    const summaryText = (await summary.textContent()) ?? '';
    const englishLabels = [
        'Credit',
        'Running Balance',
        'Debit Balance',
        'Credit Balance',
        'Amount Due',
        'Over 90 Days',
        'Allocated',
        'Actual',
        'Available',
        'Variance %',
    ];
    for (const english of englishLabels) {
        expect(
            summaryText,
            `ringkasan total tidak boleh memakai label Inggris "${english}"`,
        ).not.toContain(english);
    }
}

async function expectNoRowUnderSummary(page: Page) {
    const summary = page.getByTestId('report-summary-mobile');
    await expect(summary).toBeVisible();

    const metrics = await page.evaluate(() => {
        const summaryEl = document.querySelector(
            '[data-testid="report-summary-mobile"]',
        );
        const scroller = document.querySelector(
            '[data-slot="table-container"] > div',
        );
        if (!summaryEl || !scroller) return null;

        const summaryRect = summaryEl.getBoundingClientRect();
        const scrollerRect = scroller.getBoundingClientRect();
        const rows = [...document.querySelectorAll('tbody tr')].filter(
            (row) => {
                const rect = row.getBoundingClientRect();
                return (
                    rect.bottom > scrollerRect.top &&
                    rect.top < scrollerRect.bottom
                );
            },
        );
        const last = rows[rows.length - 1];
        if (!last) return null;
        const lastRect = last.getBoundingClientRect();

        return {
            summaryTop: summaryRect.top,
            summaryBottom: summaryRect.bottom,
            summaryLeft: summaryRect.left,
            summaryRight: summaryRect.right,
            rowTop: Math.max(lastRect.top, scrollerRect.top),
            rowBottom: Math.min(lastRect.bottom, scrollerRect.bottom),
            rowLeft: lastRect.left,
            rowRight: lastRect.right,
            scrollerTop: scrollerRect.top,
            scrollerBottom: scrollerRect.bottom,
        };
    });

    expect(metrics).not.toBeNull();
    if (!metrics) return;

    const overlaps =
        metrics.rowTop < metrics.summaryBottom &&
        metrics.rowBottom > metrics.summaryTop &&
        metrics.rowLeft < metrics.summaryRight &&
        metrics.rowRight > metrics.summaryLeft;
    expect(
        overlaps,
        'baris terakhir yang terlihat tidak boleh tertutup ringkasan total',
    ).toBe(false);

    const outsideScroller =
        metrics.summaryBottom <= metrics.scrollerTop + 1 ||
        metrics.summaryTop >= metrics.scrollerBottom - 1;
    expect(
        outsideScroller,
        'ringkasan total harus berada di luar area gulir tabel',
    ).toBe(true);
}

async function expectNumbersNotClipped(page: Page) {
    await scrollTableToEnd(page);
    const metrics = await tableContainer(page).evaluate((container) => {
        const scrollElement = container.querySelector(':scope > div');
        const identity = container.querySelector(
            'tbody tr td[data-sticky-column="identity"]',
        );
        if (!scrollElement || !identity) return null;
        const scrollerRect = scrollElement.getBoundingClientRect();
        const identityRect = identity.getBoundingClientRect();
        const cells = [
            ...container.querySelectorAll('tbody tr:first-child td'),
        ].filter((cell) => {
            const text = (cell.textContent ?? '').trim();
            if (!text.startsWith('Rp') && !text.endsWith('%')) return false;
            const rect = cell.getBoundingClientRect();
            return (
                rect.right > identityRect.right &&
                rect.left < scrollerRect.right
            );
        });

        return {
            scrollerRight: scrollerRect.right,
            cells: cells.map((cell) => {
                const rect = cell.getBoundingClientRect();
                return {
                    text: (cell.textContent ?? '').trim(),
                    scrollWidth: cell.scrollWidth,
                    clientWidth: cell.clientWidth,
                    right: rect.right,
                };
            }),
        };
    });

    expect(metrics).not.toBeNull();
    if (!metrics) return;
    expect(metrics.cells.length).toBeGreaterThan(0);
    for (const cell of metrics.cells) {
        expect(
            cell.scrollWidth,
            `nilai "${cell.text}" tidak boleh terpotong`,
        ).toBeLessThanOrEqual(cell.clientWidth + 1);
        expect(cell.right).toBeLessThanOrEqual(metrics.scrollerRight + 1);
    }
}

test.describe('Issue #689: tabel laporan mobile 390px locale id', () => {
    test.use({ viewport: MOBILE_VIEWPORT, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const report of REPORT_CASES) {
        test(`${report.name}: identitas, judul kolom, dan total tetap terlihat`, async ({
            page,
        }) => {
            await openReport(page, report);
            await expectTotalsVisible(page);
            await expectSummaryLabelsMatchHeaders(page);
            await expectNoRowUnderSummary(page);
            await scrollTableToEnd(page);
            await expectIdentityVisible(page);
            await expectStickyHeader(page);
        });

        test(`${report.name}: nilai angka tidak terpotong saat digeser maksimal`, async ({
            page,
        }) => {
            await openReport(page, report);
            await expectNumbersNotClipped(page);
        });
    }

    test('Umur Piutang: badge kolom tersembunyi menempel di tombol Kolom', async ({
        page,
    }) => {
        const responsePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname === '/api/reports/ar-aging',
            { timeout: 30000 },
        );
        await page.goto('/reports/ar-aging');
        await expectResponseOk(await responsePromise);
        await expect(page.getByTestId('mobile-card-list')).toBeVisible();
        const columnsButton = page.getByTestId('columns-button');
        const indicator = columnsButton.getByTestId('hidden-columns-indicator');
        await expect(indicator).toBeVisible();
        await expect(indicator).toHaveAttribute(
            'aria-label',
            '4 kolom disembunyikan',
        );
        await expect(indicator).toContainText('4');

        const box = await columnsButton.boundingBox();
        expect(box).not.toBeNull();
        expect(box?.height ?? 0).toBeGreaterThanOrEqual(44);

        await indicator.click();
        await expect(page.getByRole('menuitemcheckbox').first()).toBeVisible();
        await page
            .getByRole('menuitemcheckbox', { name: 'grand_total' })
            .click();
        await expect(indicator).toContainText('3 kolom disembunyikan');
        await page.keyboard.press('Escape');
    });

    test('Neraca: nama akun dibungkus per kata dengan kolom sticky dan target sentuh 44px', async ({
        page,
    }) => {
        const responsePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    '/api/reports/balance-sheet',
            { timeout: 30000 },
        );
        await page.goto('/reports/balance-sheet');
        await responsePromise;
        await expect(
            page.getByTestId('financial-mobile-filter-bar'),
        ).toBeVisible();

        const name = page
            .locator('span.break-words')
            .filter({ hasText: 'Current Assets' })
            .first();
        await expect(name).toBeVisible();

        const scroller = name.locator(
            'xpath=ancestor::*[@data-testid="financial-section-scroller"][1]',
        );
        await scroller.evaluate((element: HTMLElement) => {
            element.scrollLeft = 160;
        });

        const metrics = await name.evaluate((element) => {
            const row = element.closest(
                '[data-testid="financial-account-row"]',
            );
            const scrollerEl = element.closest<HTMLElement>(
                '[data-testid="financial-section-scroller"]',
            );
            const stickyCell = row?.querySelector('.sticky.left-0');
            const parentRect = element.parentElement
                ? element.parentElement.getBoundingClientRect()
                : null;
            const scrollerRect = scrollerEl?.getBoundingClientRect();
            const rowRect = row?.getBoundingClientRect();

            return {
                text: (element.textContent ?? '').trim(),
                overflowWrap: getComputedStyle(element).overflowWrap,
                wordBreak: getComputedStyle(element).wordBreak,
                width: element.getBoundingClientRect().width,
                parentWidth: parentRect?.width ?? 0,
                rowWidth: rowRect?.width ?? 0,
                scrollerScrollWidth: scrollerEl?.scrollWidth ?? 0,
                scrollerLeft: scrollerRect?.left ?? 0,
                scrollerRight: scrollerRect?.right ?? 0,
                stickyPosition: stickyCell
                    ? getComputedStyle(stickyCell).position
                    : null,
                stickyLeft: stickyCell
                    ? stickyCell.getBoundingClientRect().left
                    : -1,
                pageScrollWidth: document.documentElement.scrollWidth,
                pageClientWidth: document.documentElement.clientWidth,
            };
        });

        expect(metrics.text).toContain(' ');
        expect(metrics.overflowWrap).toBe('break-word');
        expect(metrics.wordBreak).toBe('normal');
        expect(metrics.width).toBeLessThanOrEqual(metrics.parentWidth + 1);
        expect(metrics.rowWidth).toBeLessThanOrEqual(
            metrics.scrollerScrollWidth + 1,
        );
        expect(metrics.scrollerRight).toBeLessThanOrEqual(390 + 1);
        expect(metrics.stickyPosition).toBe('sticky');
        expect(
            Math.abs(metrics.stickyLeft - metrics.scrollerLeft),
        ).toBeLessThanOrEqual(1);
        expect(metrics.pageScrollWidth).toBeLessThanOrEqual(
            metrics.pageClientWidth + 1,
        );

        const filterButtonBox = await page
            .getByTestId('financial-mobile-filter-button')
            .boundingBox();
        const yearTriggerBox = await page
            .getByTestId('financial-mobile-year-trigger')
            .boundingBox();
        const exportBox = await page
            .getByRole('button', { name: /^(Export|Ekspor)$/i })
            .boundingBox();
        expect(filterButtonBox?.height ?? 0).toBeGreaterThanOrEqual(44);
        expect(yearTriggerBox?.height ?? 0).toBeGreaterThanOrEqual(44);
        expect(exportBox?.height ?? 0).toBeGreaterThanOrEqual(44);
    });
});

test.describe('Kartu laporan AR/AP di mobile 390px locale id', () => {
    test.use({ viewport: MOBILE_VIEWPORT, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    const cardCases = [
        {
            name: 'Umur Piutang',
            route: '/reports/ar-aging',
            apiPath: '/api/reports/ar-aging',
            title: 'INV-E2E-MOBILE-0001',
            subtitle: 'PT Pelanggan Uji Kartu',
            detailLabel: 'Belum Jatuh Tempo',
            buildBody: () => {
                const row = (idx: number, inv: string, due: string) => ({
                    customer_invoice: {
                        id: idx,
                        invoice_number: inv,
                        invoice_date: '2026-12-01',
                        due_date: '2026-12-20',
                        status: 'sent',
                    },
                    customer: { id: idx, name: 'PT Pelanggan Uji Kartu' },
                    branch: { id: 1, name: 'Kantor Pusat' },
                    amounts: {
                        grand_total: '12500000.00',
                        amount_received: '2500000.00',
                        credit_note_amount: '0.00',
                        down_payment_applied: '0.00',
                        amount_due: due,
                    },
                    aging_buckets: {
                        current: '5000000.00',
                        '1_30': '5000000.00',
                        '31_60': '0.00',
                        '61_90': '0.00',
                        over_90: '0.00',
                    },
                });
                return {
                    data: [
                        row(1, 'INV-E2E-MOBILE-0001', '10000000.00'),
                        row(2, 'INV-E2E-MOBILE-0002', '7500000.00'),
                    ],
                    links: { first: null, last: null, prev: null, next: null },
                    meta: {
                        current_page: 1,
                        from: 1,
                        last_page: 1,
                        links: [],
                        path: '/api/reports/ar-aging',
                        per_page: 15,
                        to: 2,
                        total: 2,
                    },
                    summary: {
                        as_of_date: '2026-12-28',
                        totals: {
                            grand_total: '25000000.00',
                            amount_received: '5000000.00',
                            credit_note_amount: '0.00',
                            down_payment_applied: '0.00',
                            amount_due: '17500000.00',
                            aging_current: '10000000.00',
                            aging_1_30: '10000000.00',
                            aging_31_60: '0.00',
                            aging_61_90: '0.00',
                            aging_over_90: '0.00',
                        },
                    },
                };
            },
        },
        {
            name: 'Umur Utang',
            route: '/reports/ap-aging',
            apiPath: '/api/reports/ap-aging',
            title: 'BILL-E2E-MOBILE-0001',
            subtitle: 'PT Pemasok Uji Kartu',
            detailLabel: 'Tanggal Jatuh Tempo',
            buildBody: () => {
                const row = (idx: number, num: string) => ({
                    id: idx,
                    bill: {
                        number: num,
                        supplier_invoice_number: null,
                        bill_date: '2026-12-02',
                        due_date: '2026-12-25',
                        status: 'overdue',
                        currency: 'IDR',
                        payment_terms: null,
                        notes: null,
                    },
                    supplier: { id: idx, name: 'PT Pemasok Uji Kartu' },
                    branch: { id: 1, name: 'Kantor Pusat' },
                    references: {
                        purchase_order_number: null,
                        goods_receipt_number: null,
                    },
                    amounts: {
                        grand_total: '10000000.00',
                        amount_paid: '0.00',
                        amount_due: '10000000.00',
                    },
                    aging_buckets: {
                        current: '0.00',
                        days_1_30: '10000000.00',
                        days_31_60: '0.00',
                        days_61_90: '0.00',
                        days_over_90: '0.00',
                    },
                });
                return {
                    data: [
                        row(1, 'BILL-E2E-MOBILE-0001'),
                        row(2, 'BILL-E2E-MOBILE-0002'),
                    ],
                    links: { first: null, last: null, prev: null, next: null },
                    meta: {
                        current_page: 1,
                        from: 1,
                        last_page: 1,
                        links: [],
                        path: '/api/reports/ap-aging',
                        per_page: 15,
                        to: 2,
                        total: 2,
                    },
                    summary: {
                        as_of_date: '2026-12-28',
                        totals: {
                            grand_total: '20000000.00',
                            amount_paid: '0.00',
                            amount_due: '20000000.00',
                            current_amount: '0.00',
                            days_1_30: '20000000.00',
                            days_31_60: '0.00',
                            days_61_90: '0.00',
                            days_over_90: '0.00',
                        },
                    },
                };
            },
        },
    ];

    for (const item of cardCases) {
        test(`${item.name}: kartu lengkap tanpa tabel lebar dan tanpa overflow`, async ({
            page,
        }) => {
            await page.route(
                (url) => url.pathname.replace(/\/+$/, '') === item.apiPath,
                async (route) => {
                    await route.fulfill({
                        status: 200,
                        contentType: 'application/json',
                        body: JSON.stringify(item.buildBody()),
                    });
                },
            );

            await page.goto(item.route);
            await expect(page.getByTestId('mobile-card-list')).toBeVisible();
            await expect(page.getByTestId('mobile-card')).toHaveCount(2);

            const firstCard = page.getByTestId('mobile-card').first();
            await expect(
                firstCard.getByTestId('mobile-card-title'),
            ).toContainText(item.title);
            await expect(
                firstCard.getByTestId('mobile-card-subtitle'),
            ).toContainText(item.subtitle);
            await expect(
                firstCard.getByTestId('mobile-card-amount'),
            ).toContainText('10.000.000');
            await expect(
                firstCard.locator('dt', { hasText: item.detailLabel }).first(),
            ).toBeVisible();
            await expect(page.locator('table:visible')).toHaveCount(0);

            const overflow = await page.evaluate(() => ({
                scroll: document.documentElement.scrollWidth,
                client: document.documentElement.clientWidth,
            }));
            expect(overflow.scroll).toBeLessThanOrEqual(overflow.client);
        });
    }
});

test.describe('Issue #689: desktop 1440 tidak berubah', () => {
    test.beforeEach(async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('Buku Besar memakai tabel tanpa batas tinggi ponsel dan tanpa total mobile', async ({
        page,
    }) => {
        await openReport(page, REPORT_CASES[0]!);
        const metrics = await tableContainer(page).evaluate((container) => {
            const scrollElement = container.querySelector(':scope > div');
            const footer = container.querySelector('tfoot');

            return {
                maxHeight: scrollElement
                    ? getComputedStyle(scrollElement).maxHeight
                    : null,
                footerDisplay: footer ? getComputedStyle(footer).display : null,
            };
        });

        expect(metrics.maxHeight).toBe('none');
        expect(metrics.footerDisplay).toBe('none');
    });
});

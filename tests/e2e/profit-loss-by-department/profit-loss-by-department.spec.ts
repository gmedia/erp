import { expect, test, type Page } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { apiGet, firstId, sendJson } from '../business-flows/helpers';
import { expectResponseOk, login } from '../helpers';

const PAGE_PATH = '/reports/profit-loss-by-department';
const API_PATH = '/api/reports/profit-loss-by-department';
const SHOT_DIR = process.env.P114_SHOT_DIR;

type ReportAccount = { id: number; parent_id: number | null };

function firstLeafAccountId(accounts: ReportAccount[]): number {
    const parentIds = new Set(
        accounts.map((account) => account.parent_id).filter(Boolean),
    );
    const leaf = accounts.find((account) => !parentIds.has(account.id));
    if (!leaf) {
        throw new Error('laporan tidak memuat akun detail (leaf)');
    }

    return leaf.id;
}

async function seedPostedProfitLossMovements(page: Page): Promise<number> {
    const fiscalYears = await apiGet<{
        data: { id: number; start_date: string }[];
    }>(page, '/api/fiscal-years?per_page=50');

    let target: {
        fiscalYearId: number;
        startDate: string;
        revenueAccountId: number;
        expenseAccountId: number;
    } | null = null;
    for (const row of fiscalYears.data) {
        const report = await apiGet<{
            report: {
                revenues: ReportAccount[];
                expenses: ReportAccount[];
            };
        }>(page, `${API_PATH}?fiscal_year_id=${row.id}`);
        if (
            report.report.revenues.length > 0 &&
            report.report.expenses.length > 0
        ) {
            target = {
                fiscalYearId: row.id,
                startDate: row.start_date,
                revenueAccountId: firstLeafAccountId(report.report.revenues),
                expenseAccountId: firstLeafAccountId(report.report.expenses),
            };
            break;
        }
    }
    if (!target) {
        throw new Error(
            'tidak ada tahun fiskal dengan akun pendapatan dan beban untuk laporan laba rugi',
        );
    }

    const { startDate, revenueAccountId, expenseAccountId } = target;
    const departmentId = await firstId(page, '/api/departments?per_page=5');
    const amount = 1000000;
    const reference = `P114-${randomUUID().slice(0, 8)}`;

    const response = await sendJson(page, 'POST', '/api/journal-entries', {
        entry_date: startDate.slice(0, 10),
        reference,
        description: `Laba rugi departemen ${reference}`,
        status: 'posted',
        lines: [
            {
                account_id: expenseAccountId,
                department_id: departmentId,
                debit: amount,
                credit: 0,
            },
            {
                account_id: revenueAccountId,
                department_id: departmentId,
                debit: 0,
                credit: amount,
            },
        ],
    });
    expect(
        response.status,
        `seed jurnal laba rugi gagal: ${JSON.stringify(response.json)}`,
    ).toBeLessThan(400);

    return target.fiscalYearId;
}

async function openReport(page: Page, fiscalYearId: number) {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
    });

    const reportResponse = page.waitForResponse(
        (response) =>
            response.url().includes(API_PATH) &&
            response.url().includes(`fiscal_year_id=${fiscalYearId}`) &&
            !response.url().includes('/export') &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );
    await page.goto(`${PAGE_PATH}?fiscal_year_id=${fiscalYearId}`);
    const response = await reportResponse;
    await expectResponseOk(response);

    return (await response.json()) as {
        report: {
            departments: { key: string; name: string | null }[];
            totals: { net_income: { total: number } };
        };
    };
}

async function measureTotalColumn(page: Page) {
    const sections = await page.evaluate(() => {
        const tables = Array.from(
            document.querySelectorAll<HTMLTableElement>(
                '[data-slot="table-container"] table',
            ),
        );

        return tables.map((table) => {
            const scroller = table.parentElement as HTMLElement;
            const headers = Array.from(table.querySelectorAll('thead th'));
            const totalHeader = headers.at(-1);
            const totalRow = table.querySelector('tfoot tr:last-child');
            const cell = totalRow?.lastElementChild as HTMLElement | null;
            const box = scroller.getBoundingClientRect();
            const cellBox = cell?.getBoundingClientRect();

            return {
                headerText: totalHeader?.textContent?.trim() ?? '',
                hasTotalRow: Boolean(totalRow),
                scrollable: scroller.scrollWidth > scroller.clientWidth,
                fullyVisible:
                    !!cellBox &&
                    cellBox.left >= box.left - 0.5 &&
                    cellBox.right <= box.right + 0.5,
                text: cell?.textContent?.trim() ?? '',
            };
        });
    });

    for (const [index, section] of sections.entries()) {
        if (section.headerText !== 'Total') {
            throw new Error(
                `tabel ${index}: kolom terakhir harus "Total", ditemukan "${section.headerText}"`,
            );
        }
        if (!section.hasTotalRow) {
            throw new Error(
                `tabel ${index}: baris Total (tfoot) tidak ada; laporan kosong atau tidak memiliki mutasi`,
            );
        }
    }

    return sections;
}

async function expectTotalReachableByScroll(page: Page) {
    const scrollers = page.locator(
        '[data-slot="table-container"] .overflow-x-auto',
    );
    const count = await scrollers.count();
    expect(count).toBe(2);

    for (let index = 0; index < count; index++) {
        const scroller = scrollers.nth(index);
        const maxScrollLeft = await scroller.evaluate((element) => {
            element.scrollLeft = element.scrollWidth;
            return element.scrollWidth - element.clientWidth;
        });
        await expect
            .poll(() => scroller.evaluate((element) => element.scrollLeft))
            .toBe(maxScrollLeft);
        const sections = await measureTotalColumn(page);
        expect(sections[index].fullyVisible).toBe(true);
    }
}

test.describe('Laba Rugi per Departemen (desktop)', () => {
    test.use({ viewport: { width: 1280, height: 800 }, colorScheme: 'light' });

    test('menampilkan judul, tabel pendapatan dan beban, serta laba bersih', async ({
        page,
    }) => {
        test.setTimeout(60000);

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        await openReport(page, fiscalYearId);

        await expect(
            page.getByRole('heading', { name: 'Laba Rugi per Departemen' }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'Pendapatan', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'Beban', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Laba Bersih', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page
                .getByRole('columnheader', { name: 'Total', exact: true })
                .first(),
        ).toBeVisible();
    });

    test('kolom Total terpotong hanya bila kontainer bisa digulir horizontal (1280)', async ({
        page,
    }) => {
        test.setTimeout(60000);

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        await openReport(page, fiscalYearId);

        const sections = await measureTotalColumn(page);
        expect(sections).toHaveLength(2);
        for (const section of sections) {
            expect(section.fullyVisible || section.scrollable).toBe(true);
        }

        if (SHOT_DIR) {
            await page.screenshot({ path: `${SHOT_DIR}/114b-1280.png` });
        }

        await expectTotalReachableByScroll(page);
    });

    test('kolom Total terpotong hanya bila kontainer bisa digulir horizontal (1440)', async ({
        page,
    }) => {
        test.setTimeout(60000);
        await page.setViewportSize({ width: 1440, height: 900 });

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        await openReport(page, fiscalYearId);

        const sections = await measureTotalColumn(page);
        expect(sections).toHaveLength(2);
        for (const section of sections) {
            expect(section.fullyVisible || section.scrollable).toBe(true);
        }

        if (SHOT_DIR) {
            await page.screenshot({ path: `${SHOT_DIR}/114b-1440.png` });
        }

        await expectTotalReachableByScroll(page);
    });

    test('kolom departemen sama dengan respons API dan selalu diakhiri Total', async ({
        page,
    }) => {
        test.setTimeout(60000);

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        const body = await openReport(page, fiscalYearId);
        const headers = page.getByRole('columnheader');

        for (const department of body.report.departments) {
            const label = department.name ?? 'Tanpa Departemen';
            await expect(
                headers.filter({ hasText: label }).first(),
            ).toBeVisible();
        }

        await expect(headers.last()).toHaveText('Total');
    });

    test('Laba Bersih tetap tampil walau tidak ada akun beban (mandiri, tanpa data seed)', async ({
        page,
    }) => {
        test.setTimeout(60000);

        await page.route(
            (url) =>
                url.pathname === API_PATH && !url.pathname.endsWith('/export'),
            async (route) => {
                const response = await route.fetch();
                const json = (await response.json()) as {
                    report: { expenses: unknown[] };
                };
                json.report.expenses = [];
                await route.fulfill({ response, json });
            },
        );

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        await openReport(page, fiscalYearId);

        await expect(
            page.getByText('Laba Bersih', { exact: true }).first(),
        ).toBeVisible();
    });

    test('tidak memakai tabel kartu: tabel laporan tetap berupa tabel', async ({
        page,
    }) => {
        test.setTimeout(60000);

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        await openReport(page, fiscalYearId);

        await expect(page.locator('table').first()).toBeVisible();
    });

    test('tabel tanpa zebra dan tanpa shadow kanan permanen', async ({
        page,
    }) => {
        test.setTimeout(60000);

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        await openReport(page, fiscalYearId);

        const initial = await page.evaluate(() =>
            Array.from(
                document.querySelectorAll<HTMLElement>(
                    '[data-slot="table-container"]',
                ),
            ).map((container) => {
                const scroller =
                    container.querySelector<HTMLElement>(':scope > div');
                const after = getComputedStyle(container, '::after');

                return {
                    scrollerBoxShadow: scroller
                        ? getComputedStyle(scroller).boxShadow
                        : 'missing',
                    afterBoxShadow: after.boxShadow,
                    afterBackgroundImage: after.backgroundImage,
                    overflowRight: container.hasAttribute(
                        'data-overflow-right',
                    ),
                    zebraRows: Array.from(
                        container.querySelectorAll('tbody tr'),
                    ).filter(
                        (row) =>
                            getComputedStyle(row).backgroundColor !==
                            'rgba(0, 0, 0, 0)',
                    ).length,
                };
            }),
        );

        expect(initial).toHaveLength(2);
        for (const table of initial) {
            expect(table.scrollerBoxShadow).toBe('none');
            expect(table.afterBoxShadow).toBe('none');
            expect(table.zebraRows).toBe(0);
            if (!table.overflowRight) {
                expect(table.afterBackgroundImage).toBe('none');
            }
        }

        const scrollers = page.locator(
            '[data-slot="table-container"] .overflow-x-auto',
        );
        const scrollerCount = await scrollers.count();
        for (let index = 0; index < scrollerCount; index++) {
            await scrollers.nth(index).evaluate((element) => {
                element.scrollLeft = element.scrollWidth;
            });
        }

        await expect
            .poll(() =>
                page
                    .locator('[data-slot="table-container"]')
                    .evaluateAll((nodes) =>
                        nodes.map((node) =>
                            node.hasAttribute('data-overflow-right'),
                        ),
                    ),
            )
            .toEqual([false, false]);

        const atEnd = await page.evaluate(() =>
            Array.from(
                document.querySelectorAll<HTMLElement>(
                    '[data-slot="table-container"]',
                ),
            ).map((container) => {
                const after = getComputedStyle(container, '::after');

                return {
                    content: after.content,
                    backgroundImage: after.backgroundImage,
                    boxShadow: after.boxShadow,
                };
            }),
        );

        for (const table of atEnd) {
            expect(table.content).toBe('none');
            expect(table.backgroundImage).toBe('none');
            expect(table.boxShadow).toBe('none');
        }
    });
});

test.describe('Laba Rugi per Departemen (ponsel 390)', () => {
    test.use({
        viewport: { width: 390, height: 844 },
        colorScheme: 'light',
        hasTouch: true,
        isMobile: true,
    });

    test('tetap tabel dan bergulir horizontal tanpa melebar keluar layar', async ({
        page,
    }) => {
        test.setTimeout(60000);

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        await openReport(page, fiscalYearId);

        await expect(page.locator('table').first()).toBeVisible();

        const pageOverflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(pageOverflow).toBeLessThanOrEqual(1);

        const sections = await measureTotalColumn(page);
        expect(sections).toHaveLength(2);
        for (const section of sections) {
            expect(section.scrollable).toBe(true);
        }

        await expect
            .poll(() =>
                page
                    .locator('[data-slot="table-container"]')
                    .evaluateAll((nodes) =>
                        nodes.map((node) =>
                            node.hasAttribute('data-overflow-right'),
                        ),
                    ),
            )
            .toEqual([true, true]);

        if (SHOT_DIR) {
            await page.screenshot({ path: `${SHOT_DIR}/114b-390.png` });
        }
    });

    test('kolom Kode dan Nama Akun tetap terlihat saat digulir ke kanan', async ({
        page,
    }) => {
        test.setTimeout(60000);

        await login(page, undefined, undefined, { requireDashboard: false });
        const fiscalYearId = await seedPostedProfitLossMovements(page);
        await openReport(page, fiscalYearId);

        const codeHeader = page
            .getByRole('columnheader', { name: 'Kode', exact: true })
            .first();
        const nameHeader = page
            .getByRole('columnheader', { name: 'Nama Akun', exact: true })
            .first();
        await expect(codeHeader).toBeVisible();
        await expect(nameHeader).toBeVisible();

        const scrollers = page.locator(
            '[data-slot="table-container"] .overflow-x-auto',
        );
        const scrollerCount = await scrollers.count();
        for (let index = 0; index < scrollerCount; index++) {
            await scrollers.nth(index).evaluate((element) => {
                element.scrollLeft = element.scrollWidth;
            });
        }

        await expect(codeHeader).toBeInViewport();
        await expect(nameHeader).toBeInViewport();

        await expect
            .poll(() =>
                page
                    .locator('[data-slot="table-container"]')
                    .evaluateAll((nodes) =>
                        nodes.map((node) =>
                            node.hasAttribute('data-scrolled-left'),
                        ),
                    ),
            )
            .toEqual([true, true]);

        if (SHOT_DIR) {
            await page.screenshot({
                path: `${SHOT_DIR}/114b-390-scrolled.png`,
            });
        }
    });
});

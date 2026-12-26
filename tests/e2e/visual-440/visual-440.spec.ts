import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

test.describe('Visual #440 wave 8 mobile fixes', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('trial-balance 390: kolom Credit tidak tertutup fade tepi', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const reportResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/trial-balance') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/trial-balance');
        await expectResponseOk(await reportResponse);

        const container = page.locator('[data-slot="table-container"]').first();
        await expect(container).toBeVisible();
        const fade = await container.evaluate(
            (el) => getComputedStyle(el, '::after').backgroundImage,
        );
        expect(fade).toBe('none');
    });

    test('accounts 390: aksi baris tree terlihat tanpa hover', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const accountsResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/accounts') &&
                r.request().method() === 'GET',
        );
        await page.goto('/accounts');
        await expectResponseOk(await accountsResponse);

        const addChild = page.locator('button:has(svg.lucide-plus)').first();
        test.skip(
            (await addChild.count()) === 0,
            'Tidak ada akun di data seed',
        );
        await expect(addChild).toBeVisible();
        const opacity = await addChild.evaluate(
            (el) => getComputedStyle(el.parentElement as HTMLElement).opacity,
        );
        expect(opacity).toBe('1');
    });

    test('balance-sheet 390: kolom nilai tidak terpotong dan sejajar', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const baseResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/balance-sheet') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/balance-sheet');
        const baseRes = await baseResponse;
        await expectResponseOk(baseRes);
        const base = await baseRes.json();
        const years: { id: number }[] = base.fiscalYears ?? [];
        test.skip(years.length < 2, 'Butuh minimal dua tahun fiskal di seed');

        const compareResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/balance-sheet') &&
                r.url().includes('comparison_year_id') &&
                r.request().method() === 'GET',
        );
        const comparisonId = years.find(
            (y) => y.id !== base.selectedYearId,
        )!.id;
        await page.goto(
            `/reports/balance-sheet?fiscal_year_id=${base.selectedYearId}` +
                `&comparison_year_id=${comparisonId}`,
        );
        await expectResponseOk(await compareResponse);

        const header = page.getByText('Comparison', { exact: true }).first();
        await expect(header).toBeVisible();

        const scroller = await header.evaluate((el) => {
            let node: HTMLElement | null = el as HTMLElement;
            while (node && getComputedStyle(node).overflowX !== 'auto') {
                node = node.parentElement;
            }
            const box = node?.getBoundingClientRect();
            return box ? { right: box.right, width: box.width } : null;
        });
        expect(scroller).not.toBeNull();
        expect(scroller!.right).toBeLessThanOrEqual(390 + 1);
    });

    const comparisonReports = [
        { slug: 'balance-sheet', label: 'balance-sheet' },
        { slug: 'income-statement', label: 'income-statement' },
        { slug: 'comparative', label: 'comparative' },
    ] as const;

    for (const report of comparisonReports) {
        test(`${report.label} 390: setiap nilai Current masuk kartu`, async ({
            page,
        }) => {
            await page.setViewportSize({ width: 390, height: 844 });
            const baseResponse = page.waitForResponse(
                (r) =>
                    r.url().includes(`/api/reports/${report.slug}`) &&
                    r.request().method() === 'GET',
            );
            await page.goto(`/reports/${report.slug}`);
            const baseRes = await baseResponse;
            await expectResponseOk(baseRes);
            const base = await baseRes.json();
            const years: { id: number }[] = base.fiscalYears ?? [];
            test.skip(
                years.length < 2,
                'Butuh minimal dua tahun fiskal di seed',
            );

            const comparisonId = years.find(
                (y) => y.id !== base.selectedYearId,
            )!.id;
            const compareResponse = page.waitForResponse(
                (r) =>
                    r.url().includes(`/api/reports/${report.slug}`) &&
                    r.url().includes('comparison_year_id') &&
                    r.request().method() === 'GET',
            );
            await page.goto(
                `/reports/${report.slug}?fiscal_year_id=${base.selectedYearId}` +
                    `&comparison_year_id=${comparisonId}`,
            );
            await expectResponseOk(await compareResponse);

            const header = page.getByText('Current', { exact: true }).first();
            await expect(header).toBeVisible();

            const cells = await page
                .locator('[data-slot="card"]')
                .filter({
                    has: page.getByTestId('financial-section-scroller'),
                })
                .evaluateAll((cards) =>
                    cards.flatMap((card) => {
                        const cardRight = card.getBoundingClientRect().right;
                        return Array.from(
                            card.querySelectorAll<HTMLElement>(
                                '[data-testid="financial-account-row"] > .tabular-nums > div:first-child',
                            ),
                        ).map((el) => ({
                            text: el.textContent?.trim() ?? '',
                            right: el.getBoundingClientRect().right,
                            cardRight,
                        }));
                    }),
                );
            expect(cells.length).toBeGreaterThan(0);
            const overflow = cells.filter(
                (c) => c.text === '' || c.right > c.cardRight + 1,
            );
            expect(overflow).toEqual([]);
        });
    }

    test('comparative 390: kolom nama lebar wajar dan tidak beririsan nilai', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const baseResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/comparative') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/comparative');
        const baseRes = await baseResponse;
        await expectResponseOk(baseRes);
        const base = await baseRes.json();
        const years: { id: number }[] = base.fiscalYears ?? [];
        test.skip(years.length < 2, 'Butuh minimal dua tahun fiskal di seed');

        const comparisonId = years.find(
            (y) => y.id !== base.selectedYearId,
        )!.id;
        const compareResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/comparative') &&
                r.url().includes('comparison_year_id') &&
                r.request().method() === 'GET',
        );
        await page.goto(
            `/reports/comparative?fiscal_year_id=${base.selectedYearId}` +
                `&comparison_year_id=${comparisonId}`,
        );
        await expectResponseOk(await compareResponse);

        const header = page.getByText('Current', { exact: true }).first();
        await expect(header).toBeVisible();

        const rows = await page
            .locator('[data-testid="financial-account-row"]')
            .evaluateAll((rowElements) =>
                rowElements.map((row) => {
                    const button =
                        row.querySelector<HTMLElement>('button.text-left');
                    const value = row.querySelector<HTMLElement>(
                        ':scope > .tabular-nums > div:first-child',
                    );
                    const stickyCell =
                        row.querySelector<HTMLElement>('.sticky.left-0');
                    const nameBox = button?.getBoundingClientRect();
                    const valueBox = value?.getBoundingClientRect();
                    return {
                        name: button?.textContent?.trim() ?? '',
                        nameWidth: nameBox?.width ?? 0,
                        nameRight: nameBox?.right ?? 0,
                        rowHeight: row.getBoundingClientRect().height,
                        buttonHeight: nameBox?.height ?? 0,
                        valueLeft: valueBox?.left ?? Number.NaN,
                        stickyPosition: stickyCell
                            ? getComputedStyle(stickyCell).position
                            : null,
                    };
                }),
            );

        expect(rows.length).toBeGreaterThan(0);
        for (const row of rows) {
            expect(row.nameWidth, row.name).toBeGreaterThanOrEqual(100);
            expect(row.rowHeight, row.name).toBeLessThanOrEqual(100);
            expect(row.buttonHeight, row.name).toBeGreaterThanOrEqual(44);
            expect(row.stickyPosition, row.name).toBe('sticky');
            expect(row.nameRight, row.name).toBeLessThanOrEqual(row.valueLeft);
        }

        const pageOverflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(pageOverflow).toBeLessThanOrEqual(1);
    });

    for (const slug of [
        'balance-sheet',
        'income-statement',
        'cash-flow',
        'comparative',
    ]) {
        test(`${slug} 390: baris filter ringkas dengan target sentuh minimal 44px dan tanpa overflow halaman`, async ({
            page,
        }) => {
            await page.setViewportSize({ width: 390, height: 844 });
            const reportResponse = page.waitForResponse(
                (r) =>
                    r.url().includes(`/api/reports/${slug}`) &&
                    !r.url().includes('/export') &&
                    r.request().method() === 'GET',
            );
            await page.goto(`/reports/${slug}`);
            await expectResponseOk(await reportResponse);
            await expect(
                page.getByTestId('financial-mobile-filter-bar'),
            ).toBeVisible();

            const filterButton = page.getByTestId(
                'financial-mobile-filter-button',
            );
            const yearTrigger = page.getByTestId(
                'financial-mobile-year-trigger',
            );
            await expect(filterButton).toBeVisible();
            await expect(yearTrigger).toBeVisible();

            const filterBox = await filterButton.boundingBox();
            const yearBox = await yearTrigger.boundingBox();
            expect(filterBox?.height ?? 0).toBeGreaterThanOrEqual(44);
            expect(filterBox?.width ?? 0).toBeGreaterThanOrEqual(44);
            expect(yearBox?.height ?? 0).toBeGreaterThanOrEqual(44);
            expect(
                yearBox ? yearBox.x + yearBox.width : 999,
            ).toBeLessThanOrEqual(390);

            const barHeight = await page
                .getByTestId('financial-mobile-filter-bar')
                .evaluate((el) => el.getBoundingClientRect().height);
            expect(barHeight).toBeLessThanOrEqual(56);

            const pageOverflow = await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            );
            expect(pageOverflow).toBeLessThanOrEqual(1);
        });
    }

    test('cash-flow 390: kartu KPI 2 kolom dan tabel detail satu scroller dengan kolom akun sticky', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const reportResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/cash-flow') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/cash-flow');
        await expectResponseOk(await reportResponse);
        await expect(page.locator('table').first()).toBeVisible();

        const metrics = await page.evaluate(() => {
            const tables = Array.from(document.querySelectorAll('table'));
            const table = tables[0];
            if (!table) return null;
            const container = table.closest('[data-slot="table-container"]');
            const scrollers = container
                ? Array.from(container.querySelectorAll(':scope > div'))
                : [];
            const firstCell = table.querySelector(
                'tbody tr td[data-sticky-column="identity"]',
            );

            return {
                tableCount: tables.length,
                nestedHorizontalScrollers: scrollers.length,
                scrollerMaxHeight: scrollers[0]
                    ? getComputedStyle(scrollers[0]).maxHeight
                    : '',
                stickyPosition: firstCell
                    ? getComputedStyle(firstCell).position
                    : null,
                pageOverflow:
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            };
        });

        expect(metrics).not.toBeNull();
        expect(metrics!.tableCount).toBe(1);
        expect(metrics!.nestedHorizontalScrollers).toBe(1);
        expect(metrics!.scrollerMaxHeight).not.toBe('none');
        expect(metrics!.stickyPosition).toBe('sticky');
        expect(metrics!.pageOverflow).toBeLessThanOrEqual(1);
    });

    test('financial-dashboard 390: nilai KPI tidak terpotong kartu', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const summaryResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/financial-dashboard') &&
                r.request().method() === 'GET',
        );
        await page.goto('/financial-dashboard');
        await expectResponseOk(await summaryResponse);

        const values = page.locator('.tabular-nums.font-semibold').filter({
            hasText: 'Rp',
        });
        const count = await values.count();
        test.skip(count === 0, 'Tidak ada nilai KPI di data seed');

        for (let i = 0; i < count; i++) {
            const overflow = await values.nth(i).evaluate((el) => {
                const card = el.closest('[data-slot="card"]');
                if (!card) return false;
                return el.scrollWidth > card.clientWidth;
            });
            expect(overflow).toBe(false);
        }
    });

    // /asset-categories kini tampil sebagai kartu di ponsel (issue #701), jadi
    // pemeriksaan tata letak tabel dipindah ke laporan yang tetap berupa tabel.
    test('budget-variance 390: angka kolom angka rata kanan', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/budget-variance') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/budget-variance');
        await expectResponseOk(await listResponse);

        const cell = page
            .locator('td')
            .filter({ has: page.locator('div.tabular-nums') })
            .first();
        test.skip(
            (await cell.count()) === 0,
            'Tidak ada baris budget variance di data seed',
        );
        const align = await cell.evaluate((el) => {
            const div = el.querySelector('div') as HTMLElement;
            return getComputedStyle(div).textAlign;
        });
        expect(align).toBe('right');
    });

    test('account-mappings 390: notes terpotong dengan elipsis', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/account-mappings') &&
                r.request().method() === 'GET',
        );
        await page.goto('/account-mappings');
        await expectResponseOk(await listResponse);

        // Issue #703: account-mappings memakai kartu di ponsel; catatan tetap
        // dipotong dengan elipsis di baris detail kartu.
        const notes = page
            .getByTestId('mobile-card')
            .locator('div.truncate[title]')
            .first();
        test.skip(
            (await notes.count()) === 0,
            'Tidak ada account mapping di data seed',
        );
        const overflow = await notes.evaluate(
            (el) => getComputedStyle(el).textOverflow,
        );
        expect(overflow).toBe('ellipsis');
    });

    test('general-ledger 390: teks header sortable sejajar isi kolom', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/general-ledger') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/general-ledger');
        await expectResponseOk(await listResponse);

        const header = page.getByTestId('sort-entry-number');
        test.skip(
            (await header.count()) === 0,
            'Header sortable tidak ada di tampilan ini',
        );
        const body = page.locator('tbody tr td').nth(1);
        const [hx, bx] = await Promise.all([
            header.evaluate((el) => el.getBoundingClientRect().left),
            body.evaluate((el) => el.getBoundingClientRect().left),
        ]);
        expect(Math.abs(hx - bx)).toBeLessThanOrEqual(2);
    });

    test('budget-variance 390: header angka rata kanan seperti angkanya', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/budget-variance') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/budget-variance');
        await expectResponseOk(await listResponse);

        const header = page.getByTestId('sort-allocated');
        test.skip(
            (await header.count()) === 0,
            'Header angka tidak ada di tampilan ini',
        );
        const [hx, bx] = await Promise.all([
            header.evaluate((el) => el.getBoundingClientRect().right),
            page
                .locator('tbody tr td div.tabular-nums')
                .first()
                .evaluate((el) => el.getBoundingClientRect().right),
        ]);
        expect(Math.abs(hx - bx)).toBeLessThanOrEqual(12);
    });

    test('stock-movements: referensi SR- ditautkan seperti ST/SA', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/stock-movements') &&
                r.request().method() === 'GET',
        );
        await page.goto('/stock-movements');
        await expectResponseOk(await listResponse);

        const srLink = page.locator('a[href^="/supplier-returns?search=SR-"]');
        test.skip(
            (await srLink.count()) === 0,
            'Tidak ada referensi SR- di data seed',
        );
        await expect(srLink.first()).toBeVisible();
    });

    test('report-configurations: nama tampil sebagai kolom utama', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/report-configurations') &&
                r.request().method() === 'GET',
        );
        await page.goto('/report-configurations');
        await expectResponseOk(await listResponse);

        const firstHeader = page.locator('thead th').nth(1);
        await expect(firstHeader).toContainText('Name');
    });

    test('ar-outstanding: kolom uang rata kanan', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        const reportResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/ar-outstanding') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/ar-outstanding');
        await expectResponseOk(await reportResponse);

        const amountCell = page
            .locator('td div.tabular-nums.text-right')
            .first();
        test.skip(
            (await amountCell.count()) === 0,
            'Tidak ada piutang outstanding di data seed',
        );
        const align = await amountCell.evaluate(
            (el) => getComputedStyle(el).textAlign,
        );
        expect(align).toBe('right');

        const daysHeader = page
            .locator('thead th', { hasText: 'Days Overdue' })
            .first();
        const daysCell = page
            .locator('tbody tr td div.tabular-nums.text-right')
            .last();
        test.skip(
            (await daysCell.count()) === 0,
            'Tidak ada baris Days Overdue di data seed',
        );
        const daysAlign = await daysCell.evaluate(
            (el) => getComputedStyle(el).textAlign,
        );
        expect(daysAlign).toBe('right');
        await expect(daysHeader).toBeVisible();
    });

    test('aging-dashboard: bucket Over 90 Days terlihat di dalam kartu', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        const agingResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/aging-dashboard') &&
                r.request().method() === 'GET',
        );
        await page.goto('/aging-dashboard');
        await expectResponseOk(await agingResponse);

        const bucket = page.getByText('Over 90 Days').first();
        test.skip(
            (await bucket.count()) === 0,
            'Tidak ada data aging di data seed',
        );
        await expect(bucket).toBeInViewport();
    });

    test('depreciation-runs 390: status dan aksi tampil di kartu tanpa tumpang tindih', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const runsResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/asset-depreciation-runs') &&
                r.request().method() === 'GET',
        );
        await page.goto('/asset-depreciation-runs');
        await expectResponseOk(await runsResponse);

        await expect(page.locator('table')).toHaveCount(0);
        await expect(page.getByTestId('mobile-card-list')).toBeVisible();
        const card = page.getByTestId('mobile-card').first();
        test.skip(
            (await card.count()) === 0,
            'Tidak ada depreciation run di data seed',
        );
        await expect(card).toBeVisible();

        const statusBadge = card.locator('[data-slot="badge"]').first();
        await expect(statusBadge).toBeVisible();

        const actions = card.getByTestId('mobile-card-actions');
        await expect(actions.getByRole('button')).toBeVisible();

        const overlaps = await card.evaluate((article) => {
            const action = article
                .querySelector('[data-testid="mobile-card-actions"]')
                ?.getBoundingClientRect();
            if (!action) return false;
            const badge = article
                .querySelector('[data-slot="badge"]')
                ?.getBoundingClientRect();
            if (!badge) return false;
            return (
                badge.right > action.left + 1 && badge.left < action.right - 1
            );
        });
        expect(overlaps).toBe(false);
    });
});

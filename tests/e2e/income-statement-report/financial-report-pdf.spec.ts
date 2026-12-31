import { expect, test, type Page, type Response } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { pickLeafAccounts, postJournalForReport } from '../fixtures/accounting';
import { expectResponseOk, login } from '../helpers';

const REPORTS = [
    'income-statement',
    'balance-sheet',
    'cash-flow',
    'trial-balance',
    'comparative',
    'profit-loss-by-department',
] as const;

const isReportRequest = (response: Response, report: string) =>
    new URL(response.url()).pathname === `/api/reports/${report}` &&
    response.request().method() === 'GET';

async function openReport(page: Page, report: string, query = '') {
    const loaded = page.waitForResponse((r) => isReportRequest(r, report));
    await page.goto(`/reports/${report}${query}`);
    const response = await loaded;
    await expectResponseOk(response);

    return (await response.json()) as { selectedYearId: number };
}

/** Klik tombol PDF yang terlihat, lalu kembalikan payload dan berkas yang diunduh. */
async function downloadPdf(page: Page, report: string) {
    const responded = page.waitForResponse(
        (r) =>
            new URL(r.url()).pathname === `/api/reports/${report}/export/pdf` &&
            r.request().method() === 'POST',
    );
    const downloaded = page.waitForEvent('download');
    await page
        .getByRole('button', { name: 'Download PDF' })
        .filter({ visible: true })
        .click();
    const response = await responded;
    await expectResponseOk(response);
    const download = await downloaded;
    const content = await readFile(await download.path());

    return {
        payload: response.request().postDataJSON() as Record<string, string>,
        filename: download.suggestedFilename(),
        content,
    };
}

test.beforeEach(async ({ page }) => {
    await login(page, undefined, undefined, { requireDashboard: false });
});

for (const report of REPORTS) {
    test(`downloads the ${report} report as a PDF`, async ({ page }) => {
        const { selectedYearId } = await openReport(page, report);
        const { payload, filename, content } = await downloadPdf(page, report);

        expect(payload.fiscal_year_id).toBe(String(selectedYearId));
        expect(filename).toMatch(new RegExp(`^${report}-.+\\.pdf$`));
        expect(content.subarray(0, 5).toString()).toBe('%PDF-');
    });
}

test('the PDF request carries the filters in the URL', async ({ page }) => {
    const [cash] = await pickLeafAccounts(page, { type: 'asset' });
    const [revenue] = await pickLeafAccounts(page, { type: 'revenue' });
    await postJournalForReport(page, {
        description: `Penjualan tunai ${Date.now()}`,
        lines: [
            { accountId: cash.id, debit: 1500000 },
            { accountId: revenue.id, credit: 1500000 },
        ],
    });

    await openReport(
        page,
        'income-statement',
        '?presentation=psak118&department_id=none',
    );
    const { payload, filename } = await downloadPdf(page, 'income-statement');

    expect(payload).toMatchObject({
        presentation: 'psak118',
        department_id: 'none',
    });
    expect(filename).toMatch(/^income-statement-psak118-.+\.pdf$/);
});

for (const locale of ['en', 'id']) {
    test(`export and PDF fit the 390px header (${locale})`, async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.addInitScript(
            (value) => localStorage.setItem('app_locale', value),
            locale,
        );
        await openReport(page, 'income-statement');

        const bar = page.getByTestId('financial-mobile-filter-bar');
        const buttons = [
            bar.getByRole('button', { name: /^(Export|Ekspor)$/ }),
            bar.getByRole('button', { name: /^(Download|Unduh) PDF$/ }),
        ];
        const boxes = [];

        for (const button of buttons) {
            await expect(button).toBeVisible();
            const box = await button.boundingBox();
            expect(box).not.toBeNull();
            expect(box!.height).toBeGreaterThanOrEqual(44);
            expect(box!.width).toBeGreaterThanOrEqual(44);
            expect(box!.x + box!.width).toBeLessThanOrEqual(390);
            boxes.push(box!);
        }

        expect(Math.abs(boxes[0].y - boxes[1].y)).toBeLessThanOrEqual(1);
        expect(boxes[1].x).toBeGreaterThanOrEqual(boxes[0].x + boxes[0].width);

        const year = await page
            .getByTestId('financial-mobile-year-trigger')
            .boundingBox();
        expect(year?.width ?? 0).toBeGreaterThanOrEqual(120);
        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);
    });
}

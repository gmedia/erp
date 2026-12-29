import { expect, test, type Locator, type Page } from '@playwright/test';
import { login } from '../helpers';

/**
 * E2E halaman PSAK 116 Leases (T9A-PR8 #1695, diperluas T9A-PR9 #1696).
 *
 * Memeriksa kontrak demo (LS-2026-0001..0003), dialog detail dengan jadwal
 * amortisasi ber-tabular-nums, dialog buat kontrak, serta nol overflow
 * horizontal dan nol error konsol/halaman pada desktop dan ponsel.
 */

const PAGE_URL = '/leases';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };
const SEEDED_CONTRACTS = [
    'LS-2026-0001',
    'LS-2026-0002',
    'LS-2026-0003',
] as const;

function collectErrors(page: Page): string[] {
    const errors: string[] = [];

    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() !== 'error') return;
        const text = message.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch')) {
            return;
        }
        if (text.includes('Download the React DevTools')) {
            return;
        }
        errors.push(`console: ${text}`);
    });

    return errors;
}

async function preparePage(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openLeases(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/leases' &&
            response.request().method() === 'GET',
    );
    await page.goto(PAGE_URL);
    expect((await listResponse).status()).toBe(200);
    await expect(
        page.getByRole('heading', { level: 1, name: 'PSAK 116 Leases' }),
    ).toBeVisible();
    await expect(page.getByTestId('leases-kpi-grid')).toBeVisible();
    await expect(page.getByTestId('leases-table')).toBeVisible();
}

async function expectSeededContracts(page: Page): Promise<void> {
    const table = page.getByTestId('leases-table');

    for (const contractNumber of SEEDED_CONTRACTS) {
        await expect(
            table.getByText(contractNumber, { exact: true }),
        ).toBeVisible();
    }

    await expect(table.getByText('Warehouse Logistics Cikarang')).toBeVisible();
    await expect(table.getByText('Fleet Cold-Chain Truck')).toBeVisible();
    await expect(
        table.getByText('Office Printer Low-Value Exempt'),
    ).toBeVisible();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - window.innerWidth,
    );
    expect(overflow, 'no horizontal overflow at 390x844').toBeLessThanOrEqual(
        1,
    );
}

async function openLeaseDetail(
    page: Page,
    contractNumber: string,
): Promise<Locator> {
    const row = page
        .getByTestId('leases-table')
        .locator('tbody tr, [data-testid="mobile-card"]')
        .filter({ hasText: contractNumber });
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Actions' }).click();

    const detailResponse = page.waitForResponse((response) => {
        const pathname = new URL(response.url()).pathname;
        const segments = pathname.split('/').filter(Boolean);

        return (
            segments.length === 3 &&
            segments[0] === 'api' &&
            segments[1] === 'leases' &&
            response.request().method() === 'GET'
        );
    });

    await page
        .getByRole('menuitem', { name: 'View Schedule', exact: true })
        .click();
    expect((await detailResponse).status()).toBe(200);

    const dialog = page.getByTestId('leases-detail-dialog');
    await expect(dialog).toBeVisible();
    await expect(
        dialog.getByText(contractNumber, { exact: false }).first(),
    ).toBeVisible();

    return dialog;
}

async function expectScheduleRows(dialog: Locator): Promise<void> {
    const periodRows = dialog
        .locator('tbody tr')
        .filter({ hasText: /Period \d+/ });

    await expect(periodRows.first()).toBeVisible();
    expect(await periodRows.count()).toBeGreaterThanOrEqual(2);

    const numericCells = periodRows.first().locator('td.tabular-nums');
    expect(await numericCells.count()).toBeGreaterThanOrEqual(7);

    const styles = await numericCells.evaluateAll((cells) =>
        cells.map((cell) => {
            const style = window.getComputedStyle(cell);

            return {
                variant: style.fontVariantNumeric,
                align: style.textAlign,
            };
        }),
    );

    for (const style of styles) {
        expect(style.variant).toContain('tabular-nums');
        expect(style.align).toBe('right');
    }
}

/** Versi ponsel: baris ringkas yang bisa dibuka, dengan nominal yang sama seperti tabel desktop. */
async function expectMobileSchedule(dialog: Locator): Promise<void> {
    const items = dialog.getByTestId('lease-schedule-item');

    await expect(items.first()).toBeVisible();
    expect(await items.count()).toBeGreaterThanOrEqual(2);
    await expect(items.filter({ hasText: /Period \d+/ })).toHaveCount(
        await items.count(),
    );
    await expect(dialog.locator('table')).toHaveCount(0);

    // Satu periode terbuka otomatis; periode lain terbuka saat diketuk.
    await expect(dialog.locator('dl')).toHaveCount(1);
    const closed = items.filter({ hasNot: dialog.page().locator('dl') });
    const trigger = closed.first().getByRole('button').first();
    expect((await trigger.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(
        44,
    );
    await trigger.click();
    await expect(dialog.locator('dl')).toHaveCount(2);

    const amounts = dialog.locator('dl').first().locator('dd');
    await expect(amounts).toHaveCount(7);
    const styles = await amounts.evaluateAll((cells) =>
        cells.map((cell) => {
            const style = window.getComputedStyle(cell);

            return {
                variant: style.fontVariantNumeric,
                align: style.textAlign,
            };
        }),
    );
    for (const style of styles) {
        expect(style.variant).toContain('tabular-nums');
        expect(style.align).toBe('right');
    }
}

async function expectMobileJournals(dialog: Locator): Promise<void> {
    await dialog.getByRole('tab', { name: 'Journal Entries' }).click();
    const items = dialog.getByTestId('lease-journal-item');
    await expect(items.filter({ hasText: 'STATUTORY' }).first()).toBeVisible();
    await expect(items.filter({ hasText: 'TAX' }).first()).toBeVisible();
    await expect(dialog.locator('table')).toHaveCount(0);
}

async function closeLeaseDetail(page: Page, dialog: Locator): Promise<void> {
    await dialog.getByTestId('leases-detail-close').click();
    await expect(dialog).toBeHidden();
    await expect(page.getByTestId('leases-detail-dialog')).toBeHidden();
}

async function openAndCloseCreateDialog(page: Page): Promise<void> {
    await page.getByTestId('add-button').click();
    const dialog = page.getByTestId('leases-create-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByText('Create Lease Contract')).toBeVisible();
    await dialog.getByTestId('leases-create-cancel').click();
    await expect(dialog).toBeHidden();
}

test.describe('PSAK 116 Leases desktop 1440x900', () => {
    test.use({ viewport: DESKTOP, colorScheme: 'light' });

    test('renders seeded contracts, amortization schedule, journals, and create dialog without errors', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await preparePage(page);
        await openLeases(page);
        await expectSeededContracts(page);

        const dialog = await openLeaseDetail(page, 'LS-2026-0001');
        await expectScheduleRows(dialog);

        await dialog.getByRole('tab', { name: 'Journal Entries' }).click();
        await expect(
            dialog.getByText('STATUTORY', { exact: false }).first(),
        ).toBeVisible();
        await expect(
            dialog.getByText('TAX', { exact: false }).first(),
        ).toBeVisible();

        await closeLeaseDetail(page, dialog);
        await openAndCloseCreateDialog(page);
        expect(errors).toEqual([]);
    });
});

test.describe('PSAK 116 Leases mobile 390x844', () => {
    test.use({ viewport: MOBILE, colorScheme: 'light' });

    test('fits viewport, renders seeded contracts, detail schedule, and create dialog without errors', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await preparePage(page);
        await openLeases(page);
        await expectSeededContracts(page);
        await expectNoHorizontalOverflow(page);

        const dialog = await openLeaseDetail(page, 'LS-2026-0001');
        await expectMobileSchedule(dialog);
        await expectNoHorizontalOverflow(page);
        await expectMobileJournals(dialog);
        await expectNoHorizontalOverflow(page);

        await closeLeaseDetail(page, dialog);
        await expectNoHorizontalOverflow(page);

        await openAndCloseCreateDialog(page);
        await expectNoHorizontalOverflow(page);
        expect(errors).toEqual([]);
    });
});

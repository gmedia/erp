import {
    expect,
    test,
    type ConsoleMessage,
    type Locator,
    type Page,
} from '@playwright/test';
import { login } from '../helpers';

/**
 * E2E Buku Akuntansi Paralel (T9A-PR3 #1693, T9A-PR10 #1697).
 *
 * Memverifikasi daftar buku (STATUTORY, IFRS, TAX), tab Multi-Book Bridge
 * dengan target IFRS dan baris delta non-nol, dialog tambah buku, nol overflow
 * horizontal di mobile, dan nol error konsol/halaman.
 */

const PAGE_URL = '/accounting-books';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };

interface ErrorCollector {
    errors: string[];
    dispose: () => void;
}

function collectPageErrors(page: Page): ErrorCollector {
    const errors: string[] = [];

    const onPageError = (error: Error): void => {
        errors.push(`pageerror: ${error.message}`);
    };
    const onConsole = (message: ConsoleMessage): void => {
        if (message.type() !== 'error') {
            return;
        }

        const text = message.text();

        if (
            text.includes('Download the React DevTools') ||
            text.includes('Failed to send logs') ||
            text.includes('the server responded with a status of 422') ||
            text.includes('AxiosError')
        ) {
            return;
        }

        errors.push(`console: ${text}`);
    };

    page.on('pageerror', onPageError);
    page.on('console', onConsole);

    return {
        errors,
        dispose: () => {
            page.off('pageerror', onPageError);
            page.off('console', onConsole);
        },
    };
}

async function preparePage(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openAccountingBooks(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/accounting-books' &&
            response.request().method() === 'GET',
    );
    await page.goto(PAGE_URL);
    expect((await listResponse).status()).toBe(200);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Accounting Books' }),
    ).toBeVisible();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const fits = await page.evaluate(
        () => document.documentElement.scrollWidth <= window.innerWidth + 1,
    );
    expect(fits, 'no horizontal overflow').toBe(true);
}

async function findNonZeroBridgeRow(rows: Locator): Promise<Locator | null> {
    const count = await rows.count();

    for (let index = 0; index < count; index += 1) {
        const row = rows.nth(index);
        const delta = (await row.locator('td').last().innerText()).trim();

        if (
            delta !== '' &&
            delta !== '0.00' &&
            delta !== '-0.00' &&
            delta !== '—'
        ) {
            return row;
        }
    }

    return null;
}

for (const [label, viewport] of [
    ['desktop 1440x900', DESKTOP],
    ['mobile 390x844', MOBILE],
] as const) {
    test.describe(`Accounting Books ${label}`, () => {
        test.use({ viewport });

        test('lists STATUTORY, IFRS and TAX books, shows non-zero IFRS bridge rows, and opens create dialog cleanly', async ({
            page,
        }) => {
            await preparePage(page);
            const collector = collectPageErrors(page);

            try {
                await openAccountingBooks(page);

                const table = page.getByTestId('accounting-books-table');
                await expect(table).toBeVisible();

                const statutoryRow = table
                    .locator('tbody tr, [data-testid="mobile-card"]')
                    .filter({ hasText: 'STATUTORY' })
                    .first();
                await expect(statutoryRow).toBeVisible();
                await expect(statutoryRow).toContainText('leading');
                await expect(
                    statutoryRow.getByTestId('accounting-books-protected'),
                ).toBeVisible();

                for (const code of ['IFRS', 'TAX']) {
                    const row = table
                        .locator('tbody tr, [data-testid="mobile-card"]')
                        .filter({ hasText: code })
                        .first();
                    await expect(row).toBeVisible();
                    await expect(row).toContainText('extension');
                    await expect(row).toContainText('STATUTORY');
                }

                await expectNoHorizontalOverflow(page);

                const bridgeResponsePromise = page.waitForResponse(
                    (response) =>
                        new URL(response.url()).pathname ===
                            '/api/accounting-books/bridge-report' &&
                        response.request().method() === 'GET',
                );
                await page.getByTestId('accounting-books-tab-bridge').click();
                expect((await bridgeResponsePromise).status()).toBe(200);
                await expect(
                    page.getByTestId('accounting-books-bridge-table'),
                ).toBeVisible();
                await expect(
                    page.getByTestId('accounting-books-summary-base-debit'),
                ).toBeVisible();

                const targetTrigger = page.getByTestId(
                    'accounting-books-bridge-target-book',
                );
                await expect(targetTrigger).toBeVisible();
                await targetTrigger.click();
                const ifrsOption = page.getByRole('option', {
                    name: 'IFRS',
                    exact: true,
                });
                await expect(ifrsOption).toBeVisible();
                await ifrsOption.click();
                await expect(targetTrigger).toContainText('IFRS');

                const bridgeRows = page.getByTestId(
                    'accounting-books-bridge-row',
                );
                await expect(bridgeRows.first()).toBeVisible();

                const nonZeroRow = await findNonZeroBridgeRow(bridgeRows);
                expect(
                    nonZeroRow,
                    'bridge table must show at least one non-zero delta row',
                ).not.toBeNull();

                const numericCells = nonZeroRow!.locator('td.tabular-nums');
                await expect(numericCells).toHaveCount(4);
                const fontVariant = await numericCells
                    .nth(1)
                    .evaluate(
                        (element) =>
                            window.getComputedStyle(element).fontVariantNumeric,
                    );
                expect(fontVariant).toContain('tabular-nums');

                await expectNoHorizontalOverflow(page);

                await page.getByTestId('accounting-books-tab-books').click();
                await page.getByTestId('add-button').click();
                const dialog = page.getByRole('dialog');
                await expect(dialog).toBeVisible();
                await expect(
                    dialog.getByTestId('accounting-books-code'),
                ).toBeVisible();
                await expectNoHorizontalOverflow(page);

                await dialog
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await expect(dialog).toBeHidden();
                await expectNoHorizontalOverflow(page);
            } finally {
                collector.dispose();
            }

            expect(collector.errors, collector.errors.join('\n')).toEqual([]);
        });
    });
}

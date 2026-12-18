import { expect, test, type ConsoleMessage, type Page } from '@playwright/test';
import { login } from '../helpers';

/**
 * Smoke E2E Buku Akuntansi Paralel (T9A-PR3, #1693).
 *
 * Memverifikasi daftar buku (STATUTORY selalu ada), tab Multi-Book Bridge,
 * dialog tambah buku, nol overflow horizontal di mobile, dan nol error konsol/halaman.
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

for (const [label, viewport] of [
    ['desktop 1440x900', DESKTOP],
    ['mobile 390x844', MOBILE],
] as const) {
    test.describe(`Accounting Books ${label}`, () => {
        test.use({ viewport });

        test('lists STATUTORY book, opens bridge tab and create dialog, and stays error-free', async ({
            page,
        }) => {
            await preparePage(page);
            const collector = collectPageErrors(page);

            try {
                await openAccountingBooks(page);

                const table = page.getByTestId('accounting-books-table');
                await expect(table).toBeVisible();

                const statutoryRow = table
                    .getByRole('row')
                    .filter({ hasText: 'STATUTORY' })
                    .first();
                await expect(statutoryRow).toBeVisible();
                await expect(statutoryRow).toContainText('leading');
                await expect(
                    statutoryRow.getByTestId('accounting-books-protected'),
                ).toBeVisible();

                await page.getByTestId('accounting-books-tab-bridge').click();
                await expect(
                    page.getByTestId('accounting-books-bridge-table'),
                ).toBeVisible();
                await expect(
                    page.getByTestId('accounting-books-summary-base-debit'),
                ).toBeVisible();

                await expectNoHorizontalOverflow(page);

                await page.getByTestId('accounting-books-add').click();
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

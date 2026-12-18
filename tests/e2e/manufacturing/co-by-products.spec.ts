import { expect, type Locator, type Page, test } from '@playwright/test';

/**
 * E2E Process Manufacturing — Joint Outputs Panel (T9B-PR4, #1692).
 *
 * Membuka perintah produksi hasil seeder modular `process-mfg-outputs.php`
 * (`PRD-2026-0010`) pada dialog detailnya, lalu memverifikasi panel/table
 * `joint-outputs-*` menampilkan baris primary, co_product, dan by_product
 * tanpa overflow horizontal di ponsel serta tanpa galat console/halaman.
 */

const ROUTE = '/manufacturing/production-orders';
const SEEDED_ORDER_NUMBER = 'PRD-2026-0010';

function trackErrors(page: Page): string[] {
    const errors: string[] = [];

    page.on('pageerror', (error) => {
        errors.push(`pageerror: ${error.message}`);
    });
    page.on('console', (message) => {
        if (message.type() !== 'error') {
            return;
        }

        const text = message.text();

        if (
            text.includes('Failed to send logs: TypeError: Failed to fetch') ||
            text.includes('Download the React DevTools')
        ) {
            return;
        }

        errors.push(`console: ${text}`);
    });

    return errors;
}

async function searchOrder(page: Page, orderNumber: string): Promise<void> {
    await page.goto(ROUTE);
    const search = page.getByPlaceholder('Cari nomor order atau produk...');
    await expect(search).toBeVisible();
    await search.fill(orderNumber);
    await search.press('Enter');
}

async function openSeededOrderDetailDesktop(
    page: Page,
    orderNumber: string,
): Promise<Locator> {
    await searchOrder(page, orderNumber);
    const row = page.getByRole('row').filter({ hasText: orderNumber });
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: 'View' }).click();
    const dialog = page.getByRole('dialog', { name: new RegExp(orderNumber) });
    await expect(dialog).toBeVisible();

    return dialog;
}

async function openSeededOrderDetailMobile(
    page: Page,
    orderNumber: string,
): Promise<Locator> {
    await searchOrder(page, orderNumber);
    const card = page
        .getByTestId('mobile-card')
        .filter({ hasText: orderNumber });
    await expect(card).toBeVisible();
    await card.getByTestId('mobile-card-actions').getByRole('button').click();
    await page.getByRole('menuitem', { name: 'View' }).click();
    const dialog = page.getByRole('dialog', { name: new RegExp(orderNumber) });
    await expect(dialog).toBeVisible();

    return dialog;
}

async function expectJointOutputsRows(panel: Locator): Promise<void> {
    const table = panel.getByTestId('joint-outputs-table');
    await expect(table).toBeVisible();
    await expect(table.getByTestId('joint-outputs-row')).toHaveCount(3);
    await expect(table.locator('[data-role="primary"]')).toHaveCount(1);
    await expect(table.locator('[data-role="co_product"]')).toHaveCount(1);
    await expect(table.locator('[data-role="by_product"]')).toHaveCount(1);
    await expect(table).toContainText('RBD Palm Oil');
    await expect(table).toContainText('RBD Palm Stearin');
    await expect(table).toContainText('Palm Fatty Acid Distillate');
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(
        overflow,
        'halaman tidak boleh geser horizontal',
    ).toBeLessThanOrEqual(0);
}

test.describe('Process manufacturing — Joint Outputs', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
    });

    test.describe('desktop 1440x900', () => {
        test.use({ viewport: { width: 1440, height: 900 } });

        test('order produksi seeder menampilkan output bersama dan pratinjau alokasi', async ({
            page,
        }) => {
            const errors = trackErrors(page);
            const dialog = await openSeededOrderDetailDesktop(
                page,
                SEEDED_ORDER_NUMBER,
            );
            const panel = dialog.getByTestId('joint-outputs-panel');
            await expect(panel).toBeVisible();
            await expectJointOutputsRows(panel);

            const previewResponse = page.waitForResponse((response) => {
                const pathname = new URL(response.url()).pathname;

                return (
                    response.request().method() === 'POST' &&
                    pathname.startsWith(
                        '/api/manufacturing-outputs/production-orders/',
                    ) &&
                    pathname.endsWith('/preview-allocation')
                );
            });
            await panel.getByTestId('joint-outputs-preview-button').click();
            expect((await previewResponse).status()).toBe(200);

            const preview = panel.getByTestId('joint-outputs-preview');
            await expect(preview).toBeVisible();
            await expect(
                panel.getByTestId('joint-outputs-total-pool'),
            ).toContainText(/14\.500\.000/);
            await expect(
                preview.getByTestId('joint-outputs-preview-row'),
            ).toHaveCount(3);
            await expect(preview).toContainText('RBD Palm Oil');

            expect(errors, errors.join('\n')).toEqual([]);
        });
    });

    test.describe('mobile 390x844', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('panel output bersama tampil tanpa overflow horizontal', async ({
            page,
        }) => {
            const errors = trackErrors(page);
            const dialog = await openSeededOrderDetailMobile(
                page,
                SEEDED_ORDER_NUMBER,
            );
            const panel = dialog.getByTestId('joint-outputs-panel');
            await expect(panel).toBeVisible();
            await expectJointOutputsRows(panel);
            await expectNoHorizontalOverflow(page);

            expect(errors, errors.join('\n')).toEqual([]);
        });
    });
});

import { expect, test, type Page } from '@playwright/test';
import { login, openModule } from '../helpers';

const ROUTE = '/sales-promotions';
const API = '/api/sales-promotions';
const ULID = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

function collectErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch'))
            return;
        if (text.includes('Download the React DevTools')) return;
        errors.push(`console: ${text}`);
    });
    return errors;
}

async function cleanupPromotion(
    page: Page,
    ulid: string | undefined,
): Promise<void> {
    if (!ulid) return;
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) return;
    const response = await page.request.delete(`${API}/${ulid}`, {
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
    });
    expect([204, 404]).toContain(response.status());
}

test.describe('Sales promotions', () => {
    test('lists promotions, creates one, views the ULID detail, and deletes it', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        const suffix =
            `${Date.now().toString(36)}${Math.floor(Math.random() * 900 + 100)}`.toUpperCase();
        const code = `E2E-PROMO-${suffix}`;
        const name = `E2E Promotion ${suffix}`;
        let createdUlid: string | undefined;
        let deleted = false;

        try {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            await openModule(page, ROUTE, API);

            await expect(
                page.getByRole('heading', {
                    name: 'Sales Promotions',
                    level: 1,
                }),
            ).toBeVisible();
            await expect(
                page.getByTestId('sales-promotion-evaluator'),
            ).toBeVisible();

            await page
                .getByRole('button', { name: 'New Promotion', exact: true })
                .click();
            const formDialog = page.getByRole('dialog', {
                name: 'New Sales Promotion',
            });
            await expect(formDialog).toBeVisible();

            await formDialog.getByLabel('Code', { exact: true }).fill(code);
            await formDialog.getByLabel('Name', { exact: true }).fill(name);
            await formDialog
                .getByLabel('Discount Value', { exact: true })
                .fill('15');

            const detailLoaded = page.waitForResponse((response) => {
                if (response.request().method() !== 'GET') return false;
                return new RegExp(`^${API}/[^/]+$`).test(
                    new URL(response.url()).pathname,
                );
            });
            const createdResponse = page.waitForResponse(
                (response) =>
                    new URL(response.url()).pathname === API &&
                    response.request().method() === 'POST',
            );
            await formDialog
                .getByRole('button', { name: 'Save', exact: true })
                .click();
            const created = await createdResponse;
            expect(created.status()).toBe(201);
            const promotion = (
                (await created.json()) as { data: { ulid: string } }
            ).data;
            createdUlid = promotion.ulid;
            expect(promotion.ulid).toMatch(ULID);

            await expect(formDialog).toBeHidden();
            expect((await detailLoaded).status()).toBe(200);
            await expect(page).toHaveURL(
                new RegExp(`${ROUTE}/${promotion.ulid}$`, 'i'),
            );
            await expect(
                page.getByRole('heading', { name, level: 1 }),
            ).toBeVisible();
            await expect(
                page.getByText(code, { exact: true }).first(),
            ).toBeVisible();

            await page
                .getByRole('button', { name: 'Delete', exact: true })
                .click();
            const confirmDialog = page.getByRole('alertdialog', {
                name: 'Delete Sales Promotion',
            });
            await expect(confirmDialog).toBeVisible();

            const listReloaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === API,
            );
            const deleteResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'DELETE' &&
                    new URL(response.url()).pathname ===
                        `${API}/${promotion.ulid}`,
            );
            await confirmDialog
                .getByRole('button', { name: 'Delete', exact: true })
                .click();
            expect((await deleteResponse).status()).toBe(204);
            deleted = true;
            await expect(confirmDialog).toBeHidden();
            await expect(page).toHaveURL(/\/sales-promotions$/i);
            expect((await listReloaded).status()).toBe(200);
            await expect(
                page.locator('tbody tr', { hasText: code }),
            ).toHaveCount(0);

            expect(errors).toEqual([]);
        } finally {
            if (!deleted) {
                await cleanupPromotion(page, createdUlid);
            }
        }
    });
});

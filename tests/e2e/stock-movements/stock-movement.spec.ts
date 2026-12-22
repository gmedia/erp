import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const DRILLABLE_REFERENCE_PATTERN = /^(ST|SA|SO)-/;

async function findDrillableReferenceNumber(page: Page): Promise<string> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token, 'api_token must exist after login').toBeTruthy();
    if (!token) {
        throw new Error('api_token missing from localStorage');
    }

    for (const prefix of ['SA-', 'ST-', 'SO-']) {
        const response = await page.request.get(
            `/api/stock-movements?search=${encodeURIComponent(prefix)}&per_page=100`,
            {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${token}`,
                },
            },
        );
        expect(
            response.status(),
            `GET /api/stock-movements?search=${prefix}`,
        ).toBeLessThan(400);

        const body = (await response.json()) as {
            data?: Array<{ reference_number?: string | null }>;
        };
        const referenceNumber = (body.data ?? [])
            .map((row) => row.reference_number)
            .find(
                (ref): ref is string =>
                    typeof ref === 'string' &&
                    DRILLABLE_REFERENCE_PATTERN.test(ref),
            );

        if (referenceNumber) {
            return referenceNumber;
        }
    }

    throw new Error(
        'No ST-/SA-/SO- stock movement reference found via /api/stock-movements',
    );
}

test.describe('Stock Movements (Kartu Stok)', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('can view stock movements and drill down by reference', async ({
        page,
    }) => {
        const refNumber = await findDrillableReferenceNumber(page);

        const initialResponsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/stock-movements') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/stock-movements');
        await page.waitForURL('**/stock-movements', { timeout: 15000 });
        await expectResponseOk(await initialResponsePromise);

        // Wait for the table to be visible
        await expect(page.locator('table')).toBeVisible({ timeout: 15000 });

        const searchInput = page.getByRole('textbox').first();
        const searchResponsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/stock-movements') &&
                r
                    .request()
                    .headers()
                    ['accept']?.includes('application/json') === true,
        );
        await searchInput.fill(refNumber);
        await searchInput.press('Enter');
        await expectResponseOk(await searchResponsePromise);

        await expect(page.getByText(refNumber).first()).toBeVisible();

        const refLink = page
            .locator('tbody a')
            .filter({ hasText: refNumber })
            .first();
        await expect(refLink).toBeVisible({ timeout: 30000 });

        if (refNumber.toUpperCase().startsWith('ST-')) {
            const [, drillResponse] = await Promise.all([
                page.waitForURL(/\/stock-transfers\?search=/),
                page.waitForResponse((r) =>
                    r.url().includes('/api/stock-transfers'),
                ),
                refLink.click(),
            ]);
            await expectResponseOk(drillResponse);
        } else if (refNumber.toUpperCase().startsWith('SA-')) {
            const [, drillResponse] = await Promise.all([
                page.waitForURL(/\/stock-adjustments\?search=/),
                page.waitForResponse((r) =>
                    r.url().includes('/api/stock-adjustments'),
                ),
                refLink.click(),
            ]);
            await expectResponseOk(drillResponse);
        } else {
            const [, drillResponse] = await Promise.all([
                page.waitForURL(/\/inventory-stocktakes\?search=/),
                page.waitForResponse((r) =>
                    r.url().includes('/api/inventory-stocktakes'),
                ),
                refLink.click(),
            ]);
            await expectResponseOk(drillResponse);
        }

        await expect(page.getByRole('textbox').first()).toHaveValue(refNumber);
    });
});

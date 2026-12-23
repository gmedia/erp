import { expect, test } from '@playwright/test';
import { randomUUID } from 'node:crypto';

import { apiGet, authHeaders } from '../business-flows/helpers';
import { changeDateFieldValue, expectResponseOk, openModule } from '../helpers';
import { createFiscalYear, searchFiscalYear } from './helpers';

test.describe('Fiscal Year date fields', () => {
    let name = '';

    test.beforeEach(async ({ page }) => {
        name = `FY ${Date.now()}-${randomUUID().slice(0, 8)}`;
        await openModule(page, '/fiscal-years', '/api/fiscal-years');
    });

    // A leftover fiscal year shifts order-dependent assertions in later specs.
    test.afterEach(async ({ page }) => {
        const { data } = await apiGet<{ data: { ulid: string }[] }>(
            page,
            `/api/fiscal-years?search=${encodeURIComponent(name)}`,
        );
        for (const { ulid } of data) {
            const response = await page.request.delete(
                `/api/fiscal-years/${ulid}`,
                { headers: await authHeaders(page) },
            );
            expect(response.status()).toBe(204);
        }
    });

    test('can change the start date', async ({ page }) => {
        await createFiscalYear(page, { name });
        await searchFiscalYear(page, name);

        const row = page.locator('tbody tr').filter({ hasText: name }).first();
        await expect(row).toBeVisible();

        await row.getByRole('button', { name: /Actions/i }).click();
        await page.getByRole('menuitem', { name: /Edit/i }).click();

        const dialog = page.getByRole('dialog', {
            name: /Edit Fiscal Year/i,
        });
        await expect(dialog).toBeVisible();

        const startDate = await changeDateFieldValue(
            page,
            dialog,
            'Start Date',
        );

        const updateRequestPromise = page.waitForRequest(
            (request) =>
                request.url().includes('/api/fiscal-years/') &&
                ['PUT', 'PATCH'].includes(request.method()),
        );
        const updateResponsePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/api/fiscal-years/') &&
                ['PUT', 'PATCH'].includes(response.request().method()),
        );

        await dialog.getByRole('button', { name: /Update/i }).click();

        const updateRequest = await updateRequestPromise;
        const payload = updateRequest.postDataJSON() as {
            start_date?: string;
        };

        expect(payload.start_date).toBe(startDate);

        await expectResponseOk(await updateResponsePromise);
        await expect(dialog).not.toBeVisible();
    });
});

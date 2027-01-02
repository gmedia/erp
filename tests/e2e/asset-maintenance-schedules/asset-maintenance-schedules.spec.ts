import { expect, test } from '@playwright/test';
import { login, openModule } from '../helpers';

const ROUTE = '/asset-maintenance-schedules';
const API = '/api/asset-maintenance-schedules';

test.describe('Asset maintenance schedules', () => {
    test('creates, views, triggers generation, and deletes a preventive maintenance schedule', async ({
        page,
    }) => {
        const title = `E2E Preventive Inspection ${Date.now()}`;
        const today = new Date();
        const todayStr = [
            today.getFullYear(),
            String(today.getMonth() + 1).padStart(2, '0'),
            String(today.getDate()).padStart(2, '0'),
        ].join('-');

        await login(page, undefined, undefined, { requireDashboard: false });
        await openModule(page, ROUTE, API);

        await page.getByRole('button', { name: /add/i }).first().click();

        const formDialog = page.getByRole('dialog', {
            name: 'Add Maintenance Schedule',
        });
        await expect(formDialog).toBeVisible();

        // Select the first available scoped asset option.
        const assetTrigger = formDialog
            .getByRole('combobox', { name: 'Asset', exact: true })
            .first();
        await assetTrigger.click();
        const assetOption = page
            .locator('ul[aria-busy="false"] button:visible')
            .first();
        await expect(assetOption).toBeVisible();
        await assetOption.click();

        await formDialog.getByLabel('Schedule title').fill(title);
        await formDialog.getByLabel('Next due date').fill(todayStr);

        const createResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === API &&
                response.request().method() === 'POST',
        );
        await formDialog.getByRole('button', { name: 'Save schedule' }).click();
        const created = await createResponse;
        expect(created.status()).toBe(201);

        const row = page.locator('tbody tr', { hasText: title }).first();
        await expect(row).toBeVisible();

        await row.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: 'View details' }).click();

        const detailDialog = page.getByRole('dialog', { name: title });
        await expect(detailDialog).toBeVisible();

        const generateResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname.endsWith('/generate') &&
                response.request().method() === 'POST',
        );
        await detailDialog
            .getByRole('button', { name: 'Generate now' })
            .click();
        expect((await generateResponse).status()).toBe(201);
        await expect(detailDialog).toBeHidden();

        // Clean up the schedule created by this test.
        await row.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        const confirmDialog = page.getByRole('alertdialog');
        const deleteResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname.startsWith(`${API}/`) &&
                response.request().method() === 'DELETE',
        );
        await confirmDialog
            .getByRole('button', { name: 'Delete schedule' })
            .click();
        expect((await deleteResponse).status()).toBe(200);
        await expect(page.locator('tbody tr', { hasText: title })).toHaveCount(
            0,
        );
    });
});

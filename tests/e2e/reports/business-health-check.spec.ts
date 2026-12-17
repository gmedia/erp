import { expect, test } from '@playwright/test';

import { expectResponseOk, login } from '../helpers';

const TOKEN = `${Date.now().toString(36)}${Math.floor(Math.random() * 1000)}`;

test.describe('Business Health Check', () => {
    test('membuat diagnosis, menampilkan 6 dimensi, dan mengunduh PDF', async ({
        page,
    }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });

        await login(page, undefined, undefined, { requireDashboard: false });

        const listResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/business-health-checks') &&
                !response.url().includes('/pdf') &&
                response.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.goto('/reports/business-health-check');
        await expectResponseOk(await listResponse);

        await expect(
            page.getByRole('heading', { name: 'Kesehatan Bisnis' }),
        ).toBeVisible();
        await expect(page.getByTestId('bhc-table')).toBeVisible();
        await expect(page.getByTestId('bhc-row').first()).toBeVisible();
        await expect(page.locator('body')).not.toContainText(
            'business_health_check.',
        );

        await page.getByTestId('bhc-create-button').click();
        const dialog = page.getByRole('dialog', {
            name: 'Buat Diagnosis Baru',
        });
        await expect(dialog).toBeVisible();

        const title = `Evaluasi Kesehatan Bisnis Konsolidasi — Uji Operasional ${TOKEN}`;
        await dialog.getByTestId('bhc-title-input').fill(title);

        await dialog
            .getByRole('combobox', { name: 'Profil tolok ukur industri' })
            .click();
        await page.getByRole('option', { name: 'Ritel' }).click();

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().endsWith('/api/business-health-checks') &&
                response.request().method() === 'POST',
            { timeout: 30000 },
        );

        await dialog.getByTestId('bhc-submit').click();
        const created = await createResponse;
        await expectResponseOk(created);

        const payload = (await created.json()) as {
            data: { ulid: string };
        };
        const ulid = payload.data.ulid;
        expect(ulid).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/i);

        await expect(page).toHaveURL(
            new RegExp(`/reports/business-health-check/${ulid}$`),
        );
        await expect(page.getByTestId('bhc-score-value')).toHaveText(
            /^\d+([.,]\d+)?$/,
        );
        await expect(page.getByTestId('bhc-grade-badge')).toBeVisible();
        await expect(page.getByTestId('bhc-completeness')).toContainText('%');
        await expect(page.getByTestId('bhc-dimension-card')).toHaveCount(6);
        await expect(page.getByTestId('bhc-indicator-row')).toHaveCount(24);
        await expect(page.getByTestId('bhc-executive-summary')).toBeVisible();
        await expect(page.getByTestId('bhc-recommendations')).toBeVisible();
        await expect(page.locator('body')).not.toContainText(
            'business_health_check.',
        );

        const pdfResponse = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes(`/api/business-health-checks/${ulid}/pdf`) &&
                response.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.getByTestId('bhc-download-pdf').click();
        const pdf = await pdfResponse;

        expect(pdf.status()).toBe(200);
        expect(pdf.headers()['content-type']).toContain('application/pdf');
    });
});

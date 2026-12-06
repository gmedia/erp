import { expect, test } from '@playwright/test';

import { login } from '../helpers';

test.describe('Sales Quotations page', () => {
    test('halaman daftar penawaran dapat dibuka setelah login', async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page);

        await page.goto('/sales-quotations');

        await expect(page).toHaveURL(/\/sales-quotations$/);
        await expect(page.getByRole('main')).toBeVisible();
    });
});

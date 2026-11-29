import { expect, Page } from '@playwright/test';
import { expectResponseOk } from '../helpers';

export async function waitForCustomerStatementReportResponse(
    page: Page,
): Promise<void> {
    const response = await page.waitForResponse(
        (r) =>
            r.request().method() === 'GET' &&
            r.url().includes('/api/reports/customer-statement') &&
            !r.url().includes('/export'),
    );
    await expectResponseOk(response);
}

export async function openCustomerStatementReport(page: Page): Promise<void> {
    const responsePromise = waitForCustomerStatementReportResponse(page);

    await page.goto('/reports/customer-statement');
    await page.waitForURL('**/reports/customer-statement', { timeout: 15000 });
    await responsePromise;

    // Pelanggan default dipilih otomatis (issue #651) sehingga tabel langsung
    // terisi tanpa membuka dialog filter.
    await expect(page.locator('table')).toBeVisible({ timeout: 30000 });
}

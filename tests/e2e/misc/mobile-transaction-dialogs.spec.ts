import { expect, test, type Locator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

import { expectResponseOk, login, reloadAndWaitForApi } from '../helpers';
import { createCustomerInvoice } from '../customer-invoices/helpers';
import { createPurchaseOrder } from '../purchase-orders/helpers';

const EVIDENCE_DIR = 'e2e/e2e-full/mobile-transaction-dialogs';

test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

async function gotoList(
    page: Page,
    path: string,
    apiPath: string,
): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            response.url().includes(apiPath) &&
            response.request().method() === 'GET',
    );
    await page.goto(path);
    await expectResponseOk(await listResponse);
}

async function openViewDialog(
    page: Page,
    identifier: string,
): Promise<Locator> {
    const row = page.locator('tbody tr').filter({ hasText: identifier }).first();
    await expect(row).toBeVisible();
    await row.getByRole('button').last().click();
    await page.getByRole('menuitem', { name: 'View' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

function setPurchaseOrderStatus(poNumber: string, status: string): void {
    const php =
        `\\App\\Models\\PurchaseOrder::where('po_number', '${poNumber}')` +
        `->update(['status' => '${status}']);`;
    execFileSync(
        './vendor/bin/sail',
        ['artisan', 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
}

async function expectNoHorizontalScroll(locator: Locator): Promise<void> {
    const overflow = await locator.evaluate(
        (element) => element.scrollWidth - element.clientWidth,
    );
    expect(overflow).toBeLessThanOrEqual(1);
}

async function expectFooterBelowContent(dialog: Locator): Promise<void> {
    const scrollBox = await dialog
        .locator('[data-slot="view-modal-scroll"]')
        .boundingBox();
    const footerBox = await dialog
        .locator('[data-slot="dialog-footer"]')
        .boundingBox();

    expect(scrollBox).not.toBeNull();
    expect(footerBox).not.toBeNull();
    expect(footerBox!.y).toBeGreaterThanOrEqual(
        scrollBox!.y + scrollBox!.height - 1,
    );
}

test.describe('Dialog Lihat transaksi di ponsel (#688)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('dialog Lihat pesanan pembelian: item ditumpuk, satu Tutup, status berlabel', async ({
        page,
    }) => {
        await gotoList(page, '/purchase-orders', '/api/purchase-orders');
        const poNumber = await createPurchaseOrder(page);
        setPurchaseOrderStatus(poNumber, 'fully_received');
        await reloadAndWaitForApi(page, '/api/purchase-orders');

        const dialog = await openViewDialog(page, poNumber);
        const stacked = dialog.locator(
            '[data-slot="view-modal-items-stacked"]',
        );

        await expect(stacked).toBeVisible();
        await expect(stacked.getByText('Qty', { exact: true })).toBeVisible();
        await expect(
            stacked.getByText('Unit Price', { exact: true }),
        ).toBeVisible();
        await expect(
            stacked.getByText('Line Total', { exact: true }),
        ).toBeVisible();

        await expectNoHorizontalScroll(stacked);
        await expectNoHorizontalScroll(dialog);

        await expect(
            dialog.getByRole('button', { name: 'Tutup' }),
        ).toHaveCount(1);
        await expect(dialog.getByText('Diterima Penuh').first()).toBeVisible();
        await expect(dialog.getByText('fully_received')).toHaveCount(0);

        await expectFooterBelowContent(dialog);

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({ path: `${EVIDENCE_DIR}/po-view-top.png` });

        const scrollArea = dialog.locator('[data-slot="view-modal-scroll"]');
        const grandTotal = scrollArea
            .locator('[data-slot="view-field"]')
            .filter({ hasText: 'Grand Total' });
        await grandTotal.scrollIntoViewIfNeeded();
        await expect(grandTotal).toBeVisible();
        await page.screenshot({ path: `${EVIDENCE_DIR}/po-view-total.png` });

        await stacked.scrollIntoViewIfNeeded();
        await expect(stacked).toBeInViewport();
        await expect(
            stacked.getByText('Line Total', { exact: true }),
        ).toBeInViewport();
        await page.screenshot({ path: `${EVIDENCE_DIR}/po-view-bottom.png` });
    });

    test('dialog Lihat faktur pelanggan: item ditumpuk dan satu Tutup', async ({
        page,
    }) => {
        await gotoList(
            page,
            '/customer-invoices',
            '/api/customer-invoices',
        );
        const invoiceNumber = await createCustomerInvoice(page);

        const dialog = await openViewDialog(page, invoiceNumber);
        const stacked = dialog.locator(
            '[data-slot="view-modal-items-stacked"]',
        );

        await expect(stacked).toBeVisible();
        await expect(stacked.getByText('Qty', { exact: true })).toBeVisible();
        await expect(
            stacked.getByText('Line Total', { exact: true }),
        ).toBeVisible();

        await expectNoHorizontalScroll(stacked);
        await expect(
            dialog.getByRole('button', { name: 'Tutup' }),
        ).toHaveCount(1);
        await expect(dialog.getByText('Draf').first()).toBeVisible();
        await expectFooterBelowContent(dialog);

        await stacked.scrollIntoViewIfNeeded();
        await expect(stacked).toBeInViewport();
        await expect(
            stacked.getByText('Line Total', { exact: true }),
        ).toBeInViewport();

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({ path: `${EVIDENCE_DIR}/invoice-view.png` });
    });
});

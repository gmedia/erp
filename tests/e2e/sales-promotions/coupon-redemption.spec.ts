import { expect, test, type Page } from '@playwright/test';

import { apiGet, sendJson } from '../business-flows/helpers';
import { login, openModule } from '../helpers';

const ROUTE = '/sales-promotions';
const API = '/api/sales-promotions';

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

async function createSalesDocument(page: Page): Promise<{
    orderNumber: string;
    customerId: number;
}> {
    const customers = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/customers?per_page=1',
    );
    const branches = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/branches?per_page=1',
    );
    const warehouses = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/warehouses?per_page=1',
    );
    const customerId = Number(customers.data[0]?.id);
    const branchId = Number(branches.data[0]?.id);
    const warehouseId = Number(warehouses.data[0]?.id);
    expect(customerId, 'a customer must exist').toBeGreaterThan(0);
    expect(branchId, 'a branch must exist').toBeGreaterThan(0);

    const today = new Date().toISOString().slice(0, 10);
    const { status, json } = await sendJson(page, 'POST', '/api/sales-orders', {
        customer_id: customerId,
        branch_id: branchId,
        default_warehouse_id: warehouseId,
        order_date: today,
        currency: 'IDR',
        items: [
            {
                item_type: 'service',
                description: 'E2E promotion sales document',
                quantity: 1,
                unit_price: 100000,
            },
        ],
    });
    expect(status, JSON.stringify(json)).toBe(201);
    const order = json.data as { order_number: string };
    expect(order.order_number).not.toBe('');

    return { orderNumber: order.order_number, customerId };
}

test.describe('Sales promotion coupon redemption', () => {
    test('redeems a max_uses=1 coupon on a sales document and rejects the exhausted second attempt', async ({
        page,
    }) => {
        test.setTimeout(180000);
        const suffix =
            `${Date.now().toString(36)}${Math.floor(Math.random() * 900 + 100)}`.toUpperCase();
        const promoCode = `E2E-REDEEM-${suffix}`;
        const promoName = `E2E Redeem Promotion ${suffix}`;
        const couponCode = `E2E-COUPON-${suffix}`;
        let createdUlid: string | undefined;

        try {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            const salesDocument = await createSalesDocument(page);
            await openModule(page, ROUTE, API);

            await page
                .getByRole('button', { name: 'New Promotion', exact: true })
                .click();
            const formDialog = page.getByRole('dialog', {
                name: 'New Sales Promotion',
            });
            await expect(formDialog).toBeVisible();
            await formDialog
                .getByLabel('Code', { exact: true })
                .fill(promoCode);
            await formDialog
                .getByLabel('Name', { exact: true })
                .fill(promoName);
            await formDialog
                .getByLabel('Discount Value', { exact: true })
                .fill('10');
            await formDialog
                .getByRole('switch', { name: 'Requires Coupon', exact: true })
                .click();
            await expect(
                formDialog.getByRole('switch', {
                    name: 'Requires Coupon',
                    exact: true,
                }),
            ).toBeChecked();

            const detailLoaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new RegExp(`^${API}/[^/]+$`).test(
                        new URL(response.url()).pathname,
                    ),
            );
            const createdResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname === API,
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
            expect((await detailLoaded).status()).toBe(200);
            await expect(page).toHaveURL(
                new RegExp(`${ROUTE}/${promotion.ulid}$`, 'i'),
            );

            await page.getByRole('tab', { name: 'Coupons' }).click();
            await page
                .getByRole('button', { name: 'Add Coupon', exact: true })
                .click();
            const couponDialog = page.getByRole('dialog', {
                name: 'Add Coupon',
            });
            await expect(couponDialog).toBeVisible();
            await couponDialog.locator('#coupon-code').fill(couponCode);
            await couponDialog.locator('#coupon-max-uses').fill('1');

            const detailAfterCoupon = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname ===
                        `${API}/${promotion.ulid}`,
            );
            const couponCreated = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname ===
                        `${API}/${promotion.ulid}/coupons`,
            );
            await couponDialog
                .getByRole('button', { name: 'Save', exact: true })
                .click();
            expect((await couponCreated).status()).toBe(201);
            expect((await detailAfterCoupon).status()).toBe(200);
            await expect(couponDialog).toBeHidden();

            const couponRow = page
                .locator('tbody tr')
                .filter({ hasText: couponCode })
                .first();
            await expect(couponRow).toBeVisible();
            await expect(couponRow.locator('td').nth(1)).toHaveText('0');
            await expect(couponRow.locator('td').nth(2)).toHaveText('1');

            await couponRow
                .getByRole('button', { name: 'Redeem', exact: true })
                .click();
            const redeemDialog = page.getByRole('dialog', {
                name: 'Redeem Coupon',
            });
            await expect(redeemDialog).toBeVisible();
            await redeemDialog.locator('#redeem-subtotal').fill('100000');
            await redeemDialog
                .locator('#redeem-customer')
                .fill(String(salesDocument.customerId));
            await redeemDialog
                .locator('#redeem-reference-code')
                .fill(salesDocument.orderNumber);

            const detailAfterRedeem = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname ===
                        `${API}/${promotion.ulid}`,
            );
            const redeemedResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname ===
                        `${API}/${promotion.ulid}/redeem`,
            );
            await redeemDialog
                .getByRole('button', { name: 'Redeem', exact: true })
                .click();
            const redeemed = await redeemedResponse;
            expect(redeemed.status()).toBe(201);
            const redemption = (
                (await redeemed.json()) as {
                    data: {
                        discount_amount: string;
                        reference_type: string;
                        reference_code: string;
                        coupon: { code: string };
                    };
                }
            ).data;
            expect(redemption.discount_amount).toBe('10000.0000');
            expect(redemption.reference_type).toBe('sales_order');
            expect(redemption.reference_code).toBe(salesDocument.orderNumber);
            expect(redemption.coupon.code).toBe(couponCode);
            expect((await detailAfterRedeem).status()).toBe(200);
            await expect(redeemDialog).toBeHidden();

            await expect(couponRow.locator('td').nth(1)).toHaveText('1');
            await page.getByRole('tab', { name: 'Overview' }).click();
            await expect(
                page.getByText('1 used', { exact: true }),
            ).toBeVisible();

            const redemptionsLoaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname ===
                        `${API}/${promotion.ulid}/redemptions`,
            );
            await page.getByRole('tab', { name: 'Redemptions' }).click();
            expect((await redemptionsLoaded).status()).toBe(200);
            const redemptionRow = page
                .locator('tbody tr')
                .filter({ hasText: couponCode })
                .first();
            await expect(redemptionRow).toContainText(
                `sales_order ${salesDocument.orderNumber}`,
            );
            await expect(redemptionRow).toContainText(/10[.,]000/);

            await page.getByRole('tab', { name: 'Coupons' }).click();
            await couponRow
                .getByRole('button', { name: 'Redeem', exact: true })
                .click();
            const secondDialog = page.getByRole('dialog', {
                name: 'Redeem Coupon',
            });
            await expect(secondDialog).toBeVisible();
            await secondDialog.locator('#redeem-subtotal').fill('100000');
            await secondDialog
                .locator('#redeem-customer')
                .fill(String(salesDocument.customerId));
            await secondDialog
                .locator('#redeem-reference-code')
                .fill(salesDocument.orderNumber);

            const rejectedResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname ===
                        `${API}/${promotion.ulid}/redeem`,
            );
            await secondDialog
                .getByRole('button', { name: 'Redeem', exact: true })
                .click();
            const rejected = await rejectedResponse;
            expect(rejected.status()).toBe(422);
            expect(await rejected.json()).toMatchObject({
                error_code: 'sales_promotion.coupon_usage_limit_reached',
            });
            await expect(secondDialog.getByRole('alert')).toContainText(
                'This coupon has reached its usage limit.',
            );
            await expect(secondDialog).toBeVisible();

            await secondDialog
                .getByRole('button', { name: 'Cancel', exact: true })
                .click();
            await expect(secondDialog).toBeHidden();
            await expect(couponRow.locator('td').nth(1)).toHaveText('1');

            const fresh = await apiGet<{
                data: {
                    used_count: number;
                    coupons: Array<{ code: string; used_count: number }>;
                };
            }>(page, `${API}/${promotion.ulid}`);
            expect(fresh.data.used_count).toBe(1);
            expect(
                fresh.data.coupons.find((coupon) => coupon.code === couponCode)
                    ?.used_count,
            ).toBe(1);
        } finally {
            await cleanupPromotion(page, createdUlid);
        }
    });
});

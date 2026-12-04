import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { DEFAULT_E2E_EMAIL, expectResponseOk, login } from '../helpers';
import {
    VEHICLE_LOAN_REQUEST_PATH,
    pickVehicleLoanDate,
    pickVehicleLoanTime,
} from './helpers';

const enLang = JSON.parse(
    readFileSync(resolve(process.cwd(), 'lang/en.json'), 'utf8'),
) as {
    vehicle_loan_page: Record<string, Record<string, string>>;
};
const detailText = enLang.vehicle_loan_page.detail_page;
const requestText = enLang.vehicle_loan_page.request;

test.describe('Vehicle Loans submit navigates to I-01 (#850)', () => {
    test.use({ locale: 'en-US' });

    test.beforeEach(async ({ page }) => {
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
    });

    test('submitting a new request moves to the I-01 detail page with print action', async ({
        page,
    }) => {
        await page.goto(VEHICLE_LOAN_REQUEST_PATH);

        const tomorrow = new Date(Date.now() + 24 * 60 * 60 * 1000);
        const dayAfter = new Date(tomorrow.getTime() + 3 * 60 * 60 * 1000);
        await pickVehicleLoanDate(page, 'start_at', tomorrow);
        await pickVehicleLoanTime(page, 'start_at', '08:00');
        await pickVehicleLoanDate(page, 'end_at', dayAfter);
        await pickVehicleLoanTime(page, 'end_at', '11:00');
        await page.locator('#purpose').fill('E2E navigasi setelah kirim #850');

        const submitResponse = page.waitForResponse(
            (response) =>
                /\/api\/vehicle-loans\/\d+\/submit$/.test(
                    new URL(response.url()).pathname,
                ) && response.request().method() === 'POST',
        );
        await page
            .getByRole('button', { name: requestText.submit_button })
            .click();
        const response = await submitResponse;
        await expectResponseOk(response);
        const id = /\/vehicle-loans\/(\d+)\/submit/.exec(response.url())?.[1];
        if (!id) throw new Error('Submit response URL has no loan id');

        await expect(page).toHaveURL(new RegExp(`/vehicle-loans/${id}$`));
        await expect(page.getByRole('heading', { level: 1 })).toContainText(
            detailText.title_prefix.split(' ')[0],
        );
        await expect(
            page.getByText(detailText.section_borrower, { exact: true }),
        ).toBeVisible();
        await expect(page.locator('#purpose')).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: detailText.print, exact: true }),
        ).toBeVisible();
    });
});

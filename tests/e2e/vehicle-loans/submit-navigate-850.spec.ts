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
const requestText = enLang.vehicle_loan_page.request;
const myText = enLang.vehicle_loan_page.my;

test.describe('Vehicle Loans submit kembali ke Peminjaman Saya (#850, #859)', () => {
    test.use({ locale: 'en-US' });

    test.beforeEach(async ({ page }) => {
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
    });

    test('submit permintaan baru pindah ke Peminjaman Saya dan menyorot baris', async ({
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
                /\/api\/vehicle-loans\/[0-9A-HJKMNP-TV-Z]{26}\/submit$/i.test(
                    new URL(response.url()).pathname,
                ) && response.request().method() === 'POST',
        );
        await page
            .getByRole('button', { name: requestText.submit_button })
            .click();
        const response = await submitResponse;
        await expectResponseOk(response);
        const id = /\/vehicle-loans\/([0-9A-HJKMNP-TV-Z]{26})\/submit/i.exec(
            response.url(),
        )?.[1];
        if (!id) throw new Error('Submit response URL has no loan ulid');

        await expect(page).toHaveURL(
            new RegExp(`/vehicle-loans/my\\?highlight=${id}$`),
        );
        await expect(
            page.getByRole('heading', { name: myText.title }),
        ).toBeVisible();

        const highlighted = page.locator('[data-highlighted="true"]:visible');
        await expect(highlighted.first()).toBeVisible();
        await expect(
            highlighted
                .first()
                .getByRole('link', { name: myText.action_detail }),
        ).toHaveAttribute('href', `/vehicle-loans/${id}`);
        await expect(page.locator('#purpose')).toHaveCount(0);
    });
});

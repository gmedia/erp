import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { DEFAULT_E2E_EMAIL, expectResponseOk, login } from '../helpers';
import {
    VEHICLE_LOAN_RETURN_PATH,
    apiRequest,
    seedApprovedLoan,
    seedHandedOverPickupForLoan,
    submitVehicleLoanPickup,
    waitForChunkedUploadComplete,
} from './helpers';

const enLang = JSON.parse(
    readFileSync(resolve(process.cwd(), 'lang/en.json'), 'utf8'),
) as {
    vehicle_loan_page: Record<string, Record<string, string>>;
};
const myText = enLang.vehicle_loan_page.my;
const returnText = enLang.vehicle_loan_page.return;

const PNG = {
    name: 'bukti.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        'base64',
    ),
};

async function fetchLoanCode(page: Page, loanId: string): Promise<string> {
    const response = await apiRequest(
        page,
        'get',
        `/api/vehicle-loans/${loanId}`,
    );
    expect(response.ok()).toBeTruthy();
    const body = (await response.json()) as { data: { code: string } };

    return body.data.code;
}

async function expectHighlightedMyLoan(page: Page, loanId: string) {
    await expect(page).toHaveURL(
        new RegExp(`/vehicle-loans/my\\?highlight=${loanId}$`),
    );
    const highlighted = page
        .locator('[data-highlighted="true"]:visible')
        .first();
    await expect(highlighted).toBeVisible();
    await expect(
        highlighted.getByRole('link', { name: myText.action_detail }),
    ).toHaveAttribute('href', `/vehicle-loans/${loanId}`);
}

test.describe('Peminjaman Saya menyorot baris setelah submit (#859)', () => {
    test.use({ locale: 'en-US' });

    test.beforeEach(async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
    });

    test('submit pengambilan kembali ke Peminjaman Saya dan menyorot pinjaman terkait', async ({
        page,
    }) => {
        const loanId = await seedApprovedLoan(page);
        const code = await fetchLoanCode(page, loanId);

        await submitVehicleLoanPickup(page, code);

        await expectHighlightedMyLoan(page, loanId);
    });

    test('submit pengembalian kembali ke Peminjaman Saya dan menyorot pinjaman terkait', async ({
        page,
    }) => {
        const loanId = await seedApprovedLoan(page);
        const pickupId = await seedHandedOverPickupForLoan(page, loanId);
        const code = await fetchLoanCode(page, loanId);

        await page.goto(VEHICLE_LOAN_RETURN_PATH);
        const loadResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/vehicle-loans/my') &&
                response.request().method() === 'GET',
        );
        await page
            .getByRole('button', {
                name: new RegExp(returnText.load_button, 'i'),
            })
            .click();
        await expectResponseOk(await loadResponse);

        await page.locator('#pickup').click();
        await page
            .getByRole('option')
            .filter({ hasText: code })
            .first()
            .click();

        const handoverComplete = waitForChunkedUploadComplete(page);
        await page.locator('#handover').setInputFiles(PNG);
        await expectResponseOk(await handoverComplete);

        const conditionComplete = waitForChunkedUploadComplete(page);
        await page
            .locator('#condition')
            .setInputFiles({ ...PNG, name: 'kondisi.png' });
        await expectResponseOk(await conditionComplete);

        const submitResponse = page.waitForResponse(
            (response) =>
                response.url().includes(`/pickups/${pickupId}/returns`) &&
                response.request().method() === 'POST',
        );
        await page
            .getByRole('button', { name: returnText.submit_button })
            .click();
        await expectResponseOk(await submitResponse);

        await expectHighlightedMyLoan(page, loanId);
    });
});

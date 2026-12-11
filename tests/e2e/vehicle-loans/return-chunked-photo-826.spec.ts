import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';
import {
    CHUNKED_PHOTO_PNG,
    CHUNKED_PHOTO_VIEWPORTS,
    VEHICLE_LOAN_RETURN_PATH,
    waitForChunkedUploadComplete,
} from './helpers';

const RETURN_PICKUP = {
    id: 826101,
    ulid: '01J826101AAAAAAAAAAAAAAAA',
    code: 'VL-E2E-826R',
    plate_number: 'B 8262 XYZ',
    requester_name: 'Budi Santoso',
    driver_name: 'Agus Wijaya',
    purpose: 'Perjalanan dinas',
    start_at: '2026-12-01T08:00:00+07:00',
    end_at: '2026-12-01T17:00:00+07:00',
    status: 'pickup_done',
    pickup: {
        id: 826201,
        ulid: '01J826201AAAAAAAAAAAAAAAA',
        vehicle_loan_id: 826101,
        key_handover_at: '2026-12-01T08:05:00+07:00',
    },
};

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

for (const viewport of CHUNKED_PHOTO_VIEWPORTS) {
    test.describe(`pengembalian kendaraan @${viewport.label}`, () => {
        test.beforeEach(async ({ page }) => {
            await page.setViewportSize({
                width: viewport.width,
                height: viewport.height,
            });
            await login(page);
            await mockMyLoans(page);
            await page.goto(VEHICLE_LOAN_RETURN_PATH);
            await loadAndSelectPickup(page);
        });

        test('mengunggah dua foto lewat chunk upload dan mengirim token (id)', async ({
            page,
        }) => {
            const handoverComplete = waitForChunkedUploadComplete(page);
            await page.locator('#handover').setInputFiles({
                name: 'serah-terima.png',
                mimeType: 'image/png',
                buffer: CHUNKED_PHOTO_PNG,
            });
            expect((await handoverComplete).ok()).toBeTruthy();
            await expect(
                page.getByText('Siap: serah-terima.png'),
            ).toBeVisible();

            const conditionComplete = waitForChunkedUploadComplete(page);
            await page.locator('#condition').setInputFiles({
                name: 'kondisi.png',
                mimeType: 'image/png',
                buffer: CHUNKED_PHOTO_PNG,
            });
            expect((await conditionComplete).ok()).toBeTruthy();
            await expect(page.getByText('Siap: kondisi.png')).toBeVisible();

            const submit = page.waitForResponse(
                (response) =>
                    response.url().includes('/returns') &&
                    response.request().method() === 'POST',
            );
            await page
                .getByRole('button', { name: 'Kirim Pengembalian' })
                .click();

            const body = (await submit).request().postData() ?? '';
            expect(body).toContain('handover_upload_id');
            expect(body).toContain('condition_upload_id');
            expect(body).not.toContain('name="handover_photo"');
            expect(body).not.toContain('name="condition_photo"');
        });

        test('odometer akhir terisi dan pengembalian berhasil dikirim (id, #848)', async ({
            page,
        }) => {
            await page.route(
                `**/api/vehicle-loans/pickups/${RETURN_PICKUP.pickup.ulid}/returns`,
                (route) =>
                    route.fulfill({
                        status: 201,
                        contentType: 'application/json',
                        body: JSON.stringify({ id: 826301 }),
                    }),
            );

            const handoverComplete = waitForChunkedUploadComplete(page);
            await page.locator('#handover').setInputFiles({
                name: 'serah-terima.png',
                mimeType: 'image/png',
                buffer: CHUNKED_PHOTO_PNG,
            });
            expect((await handoverComplete).ok()).toBeTruthy();

            const conditionComplete = waitForChunkedUploadComplete(page);
            await page.locator('#condition').setInputFiles({
                name: 'kondisi.png',
                mimeType: 'image/png',
                buffer: CHUNKED_PHOTO_PNG,
            });
            expect((await conditionComplete).ok()).toBeTruthy();

            await page.locator('#odometer').fill('100000');

            const submit = page.waitForRequest(
                (request) =>
                    request.url().includes('/returns') &&
                    request.method() === 'POST',
            );
            await page
                .getByRole('button', { name: 'Kirim Pengembalian' })
                .click();

            const body = (await submit).postData() ?? '';
            expect(body).toContain('odometer_end');
            expect(body).toContain('100000');
            expect(body).not.toContain('name="odometer_start"');
            await expect(
                page.getByText(/harus lebih besar atau sama|must be greater than or equal/),
            ).toHaveCount(0);
        });

        test('tombol kirim tetap nonaktif sampai kedua foto selesai diunggah (id)', async ({
            page,
        }) => {
            const submitButton = page.getByRole('button', {
                name: 'Kirim Pengembalian',
            });
            await expect(submitButton).toBeDisabled();

            const handoverComplete = waitForChunkedUploadComplete(page);
            await page.locator('#handover').setInputFiles({
                name: 'serah-terima.png',
                mimeType: 'image/png',
                buffer: CHUNKED_PHOTO_PNG,
            });
            expect((await handoverComplete).ok()).toBeTruthy();

            await expect(submitButton).toBeDisabled();
        });
    });
}

async function mockMyLoans(page: Page): Promise<void> {
    await page.route('**/api/vehicle-loans/my**', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ data: [RETURN_PICKUP] }),
        }),
    );
}

async function loadAndSelectPickup(page: Page): Promise<void> {
    await page
        .getByRole('button', { name: 'Muat Data Pengambilan Saya' })
        .click();
    await page.locator('#pickup').click();
    await page
        .getByRole('option', { name: new RegExp(RETURN_PICKUP.code) })
        .click();
}

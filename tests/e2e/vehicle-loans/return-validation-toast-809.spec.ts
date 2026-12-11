import { expect, test } from '@playwright/test';
import { login } from '../helpers';
import {
    VEHICLE_LOAN_RETURN_PATH,
    waitForChunkedUploadComplete,
} from './helpers';

const SERVER_VALIDATION_MESSAGE = 'Ukuran foto serah terima maksimal 20 MB.';

const PNG_BYTES = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    'base64',
);

const PICKUP_LOAN = {
    id: 809001,
    ulid: '01J809001AAAAAAAAAAAAAAAA',
    code: 'VL-E2E-809',
    plate_number: 'B 8091 XYZ',
    requester_name: 'Budi Santoso',
    driver_name: 'Agus Wijaya',
    purpose: 'Perjalanan dinas',
    start_at: '2026-12-01T08:00:00+07:00',
    end_at: '2026-12-01T17:00:00+07:00',
    pickup: {
        id: 809101,
        ulid: '01J809101AAAAAAAAAAAAAAAA',
        vehicle_loan_id: 809001,
        key_handover_at: '2026-12-01T08:05:00+07:00',
    },
};

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

test('return 422 shows the server validation message in the toast (locale id, 390px)', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page);

    // Daftar pickup disuplai dari route mock agar spec mandiri (tidak
    // bergantung pada data hasil test lain atau seed).
    await page.route('**/api/vehicle-loans/my?**', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ data: [PICKUP_LOAN] }),
        }),
    );

    await page.route(
        `**/api/vehicle-loans/pickups/${PICKUP_LOAN.pickup.ulid}/returns`,
        (route) =>
            route.fulfill({
                status: 422,
                contentType: 'application/json',
                body: JSON.stringify({
                    message:
                        'The handover photo may not be greater than 20 MB.',
                    errors: {
                        handover_photo: [SERVER_VALIDATION_MESSAGE],
                    },
                }),
            }),
    );

    await page.goto(VEHICLE_LOAN_RETURN_PATH);

    await page
        .getByRole('button', { name: 'Muat Data Pengambilan Saya' })
        .click();
    await page.locator('#pickup').click();
    await page
        .getByRole('option', { name: new RegExp(PICKUP_LOAN.plate_number) })
        .click();

    const handoverComplete = waitForChunkedUploadComplete(page);
    await page.locator('#handover').setInputFiles({
        name: 'handover.png',
        mimeType: 'image/png',
        buffer: PNG_BYTES,
    });
    expect((await handoverComplete).ok()).toBeTruthy();

    const conditionComplete = waitForChunkedUploadComplete(page);
    await page.locator('#condition').setInputFiles({
        name: 'condition.png',
        mimeType: 'image/png',
        buffer: PNG_BYTES,
    });
    expect((await conditionComplete).ok()).toBeTruthy();

    const returnResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/returns') &&
            response.request().method() === 'POST',
    );

    await page.getByRole('button', { name: 'Kirim Pengembalian' }).click();

    expect((await returnResponse).status()).toBe(422);
    const toast = page.locator('[data-sonner-toast]').filter({
        hasText: SERVER_VALIDATION_MESSAGE,
    });
    await expect(toast).toBeVisible();
    await expect(page.getByText('Gagal mencatat pengembalian.')).toHaveCount(0);

    const submitButton = page.getByRole('button', {
        name: 'Kirim Pengembalian',
    });
    const [toastBox, buttonBox] = await Promise.all([
        toast.boundingBox(),
        submitButton.boundingBox(),
    ]);
    expect(toastBox).not.toBeNull();
    expect(buttonBox).not.toBeNull();
    if (toastBox && buttonBox) {
        const overlaps =
            toastBox.x < buttonBox.x + buttonBox.width &&
            toastBox.x + toastBox.width > buttonBox.x &&
            toastBox.y < buttonBox.y + buttonBox.height &&
            toastBox.y + toastBox.height > buttonBox.y;
        expect(overlaps).toBe(false);
    }
});

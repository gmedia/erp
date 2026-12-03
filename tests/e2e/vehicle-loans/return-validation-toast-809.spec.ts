import { expect, test } from '@playwright/test';
import { login } from '../helpers';
import { VEHICLE_LOAN_RETURN_PATH } from './helpers';

const SERVER_VALIDATION_MESSAGE =
    'Ukuran foto serah terima tidak boleh lebih dari 20480 kilobyte.';

const PICKUP_LOAN = {
    id: 809001,
    code: 'VL-E2E-809',
    plate_number: 'B 8091 XYZ',
    requester_name: 'Budi Santoso',
    driver_name: 'Agus Wijaya',
    purpose: 'Perjalanan dinas',
    start_at: '2026-12-01T08:00:00+07:00',
    end_at: '2026-12-01T17:00:00+07:00',
    pickup: {
        id: 809101,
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
        `**/api/vehicle-loans/pickups/${PICKUP_LOAN.pickup.id}/returns`,
        (route) =>
            route.fulfill({
                status: 422,
                contentType: 'application/json',
                body: JSON.stringify({
                    message:
                        'The handover photo field must not be greater than 20480 kilobytes.',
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

    await page.locator('#handover').setInputFiles({
        name: 'handover.jpg',
        mimeType: 'image/jpeg',
        buffer: Buffer.alloc(1024, 1),
    });
    await page.locator('#condition').setInputFiles({
        name: 'condition.jpg',
        mimeType: 'image/jpeg',
        buffer: Buffer.alloc(1024, 1),
    });

    const returnResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/returns') &&
            response.request().method() === 'POST',
    );

    await page.getByRole('button', { name: 'Kirim Pengembalian' }).click();

    expect((await returnResponse).status()).toBe(422);
    await expect(page.getByText(SERVER_VALIDATION_MESSAGE)).toBeVisible();
    await expect(page.getByText('Gagal mencatat pengembalian.')).toHaveCount(0);
});

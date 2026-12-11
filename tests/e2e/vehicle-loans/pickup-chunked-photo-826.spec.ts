import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';
import {
    CHUNKED_PHOTO_PNG,
    CHUNKED_PHOTO_VIEWPORTS,
    VEHICLE_LOAN_PICKUP_PATH,
    waitForChunkedUploadComplete,
} from './helpers';

const PICKUP_LOAN = {
    id: 826001,
    ulid: '01J826001AAAAAAAAAAAAAAAA',
    code: 'VL-E2E-826',
    plate_number: 'B 8261 XYZ',
    requester_name: 'Budi Santoso',
    driver_name: 'Agus Wijaya',
    purpose: 'Perjalanan dinas',
    start_at: '2026-12-01T08:00:00+07:00',
    end_at: '2026-12-01T17:00:00+07:00',
    status: 'approved',
};

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

for (const viewport of CHUNKED_PHOTO_VIEWPORTS) {
    test.describe(`pengambilan kendaraan @${viewport.label}`, () => {
        test.beforeEach(async ({ page }) => {
            await page.setViewportSize({
                width: viewport.width,
                height: viewport.height,
            });
            await login(page);
            await mockApprovedLoans(page);
            await page.goto(VEHICLE_LOAN_PICKUP_PATH);
            await loadAndSelectLoan(page);
        });

        test('mengunggah selfie lewat chunk upload dan mengirim token (id)', async ({
            page,
        }) => {
            const complete = waitForChunkedUploadComplete(page);
            await page.locator('#selfie').setInputFiles({
                name: 'selfie.png',
                mimeType: 'image/png',
                buffer: CHUNKED_PHOTO_PNG,
            });
            expect((await complete).ok()).toBeTruthy();

            await expect(page.getByText('Siap: selfie.png')).toBeVisible();

            const submit = page.waitForResponse(
                (response) =>
                    response
                        .url()
                        .includes(
                            `/api/vehicle-loans/${PICKUP_LOAN.ulid}/pickups`,
                        ) &&
                    response.request().method() === 'POST',
            );
            await page
                .getByRole('button', { name: 'Kirim Pengambilan' })
                .click();

            const body = (await submit).request().postData() ?? '';
            expect(body).toContain('selfie_upload_id');
            expect(body).not.toContain('name="selfie_photo"');
        });

        test('menolak berkas di atas 20 MB dengan pesan MB sebelum unggah (id)', async ({
            page,
        }) => {
            const uploads: string[] = [];
            page.on('request', (request) => {
                if (request.url().includes('/api/uploads')) {
                    uploads.push(request.url());
                }
            });

            await page.locator('#selfie').setInputFiles({
                name: 'besar.jpg',
                mimeType: 'image/jpeg',
                buffer: Buffer.alloc(20 * 1024 * 1024 + 1, 1),
            });

            await expect(
                page.getByText('Ukuran berkas maksimal 20 MB.'),
            ).toBeVisible();
            expect(uploads).toHaveLength(0);
        });
    });
}

async function mockApprovedLoans(page: Page): Promise<void> {
    await page.route('**/api/vehicle-loans/pickup-queue**', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ data: [PICKUP_LOAN] }),
        }),
    );
}

async function loadAndSelectLoan(page: Page): Promise<void> {
    await page
        .getByRole('button', { name: 'Muat Permintaan Disetujui' })
        .click();
    await page.locator('#loan').click();
    await page
        .getByRole('option', { name: new RegExp(PICKUP_LOAN.code) })
        .click();
}

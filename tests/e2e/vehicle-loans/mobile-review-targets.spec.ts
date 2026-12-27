import { expect, test, type Locator, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';
import {
    CHUNKED_PHOTO_PNG,
    seedApprovedLoan,
    VEHICLE_LOAN_DASHBOARD_PATH,
    VEHICLE_LOAN_PICKUP_PATH,
    VEHICLE_LOAN_QR_CODES_PATH,
    VEHICLE_LOAN_RETURN_PATH,
    VEHICLE_LOAN_SECURITY_PATH,
    waitForChunkedUploadComplete,
} from './helpers';

const MIN_TOUCH_TARGET = 44;

const LONG_PHOTO_NAME =
    'IMG_20261227_101530_foto_bukti_serah_terima_kendaraan_operasional.png';

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await page.setViewportSize({ width: 390, height: 844 });
});

async function expectTouchTarget(target: Locator, label: string) {
    await expect(target, label).toBeVisible();
    const box = await target.boundingBox();
    expect(box?.height ?? 0, `${label} height`).toBeGreaterThanOrEqual(
        MIN_TOUCH_TARGET,
    );
}

// The app shell clips horizontal overflow, so the document width alone would
// not reveal content that runs past the right edge of the screen.
async function expectNoHorizontalOverflow(page: Page) {
    const overflow = await page.evaluate(() => ({
        document: document.documentElement.scrollWidth - window.innerWidth,
        clipped: Array.from(document.querySelectorAll('main > div.mx-auto *'))
            .filter((node) => {
                const rect = node.getBoundingClientRect();

                return rect.width > 0 && rect.right > window.innerWidth + 1;
            })
            .map((node) => node.outerHTML.slice(0, 120)),
    }));

    expect(overflow.document, 'document overflow').toBeLessThanOrEqual(0);
    expect(overflow.clipped, 'elements past the right edge').toEqual([]);
}

async function uploadPhoto(page: Page, inputId: string) {
    const complete = waitForChunkedUploadComplete(page);
    await page.locator(`#${inputId}`).setInputFiles({
        name: LONG_PHOTO_NAME,
        mimeType: 'image/png',
        buffer: CHUNKED_PHOTO_PNG,
    });
    await expectResponseOk(await complete);
}

test('pickup upload and submit controls are touch sized', async ({ page }) => {
    await login(page);
    await page.goto(VEHICLE_LOAN_PICKUP_PATH);

    for (const name of [
        'Muat Permintaan Disetujui',
        'Ambil Selfie',
        'Kirim Pengambilan',
    ]) {
        await expectTouchTarget(page.getByRole('button', { name }), name);
    }
    await expectTouchTarget(page.locator('#loan'), 'loan select');
    await expectTouchTarget(page.locator('#photo_mode'), 'photo mode select');

    await uploadPhoto(page, 'selfie');

    await expect(page.getByText(`Siap: ${LONG_PHOTO_NAME}`)).toBeVisible();
    await expectTouchTarget(
        page.getByRole('button', { name: 'Hapus' }),
        'Hapus',
    );
    await expectNoHorizontalOverflow(page);
});

test('return upload and submit controls are touch sized', async ({ page }) => {
    await login(page);
    await page.goto(VEHICLE_LOAN_RETURN_PATH);

    for (const name of [
        'Muat Data Pengambilan Saya',
        'Ambil Foto Serah Terima',
        'Ambil Foto Kondisi',
        'Kirim Pengembalian',
    ]) {
        await expectTouchTarget(page.getByRole('button', { name }), name);
    }
    await expectTouchTarget(page.locator('#pickup'), 'pickup select');
    await expectTouchTarget(page.locator('#odometer'), 'odometer input');

    await uploadPhoto(page, 'handover');

    await expect(page.getByText(`Siap: ${LONG_PHOTO_NAME}`)).toBeVisible();
    await expectNoHorizontalOverflow(page);
});

test('detail, list, queue and dashboard actions are touch sized', async ({
    page,
}) => {
    await login(page);
    const loanId = await seedApprovedLoan(page);

    await page.goto(`/vehicle-loans/${loanId}`);
    await expectTouchTarget(
        page.getByRole('link', { name: 'Kembali ke daftar' }),
        'Kembali ke daftar',
    );
    await expectTouchTarget(
        page.getByRole('button', { name: 'Cetak' }),
        'Cetak',
    );
    await expectTouchTarget(
        page.getByRole('link', { name: 'Buat Pengambilan' }),
        'Buat Pengambilan',
    );
    await expectNoHorizontalOverflow(page);

    await page.goto('/vehicle-loans/my');
    const card = page.locator(`[data-slot="card"]`).filter({
        has: page.locator(`a[href="/vehicle-loans/${loanId}"]:visible`),
    });
    await expectTouchTarget(
        card.getByRole('link', { name: 'Detail' }),
        'Detail',
    );
    await expectTouchTarget(
        card.getByRole('link', { name: 'Lanjutkan Pengambilan' }),
        'Lanjutkan Pengambilan',
    );
    await expectNoHorizontalOverflow(page);

    await page.goto(VEHICLE_LOAN_SECURITY_PATH);
    await expectTouchTarget(
        page
            .locator('[data-slot="card"]')
            .getByRole('link', { name: 'Detail' })
            .first(),
        'queue Detail',
    );
    await expectNoHorizontalOverflow(page);

    await page.goto(VEHICLE_LOAN_DASHBOARD_PATH);
    await expectTouchTarget(
        page.getByRole('link', { name: 'Lihat Antrean' }),
        'Lihat Antrean',
    );
    await expectNoHorizontalOverflow(page);
});

test('QR page warns about a localhost address and an unset app scheme', async ({
    page,
}) => {
    await login(page);
    await page.route('**/api/vehicle-loans/mobile-config', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                public_base_url: 'http://localhost:82',
                deep_link_scheme: null,
                deep_link_paths: {},
                web_paths: {},
                qr_paths: {},
                photo_max_mb: 20,
            }),
        }),
    );
    await page.goto(VEHICLE_LOAN_QR_CODES_PATH);

    await expect(
        page.getByTestId('vehicle-qr-localhost-warning'),
    ).toBeVisible();
    await expect(
        page.getByText('Belum dikonfigurasi: atur CAPACITOR_APP_ID.'),
    ).toBeVisible();
    await expect(page.getByText('QR belum tersedia')).toHaveCount(4);
    await expectTouchTarget(
        page.getByRole('button', { name: 'Cetak' }),
        'Cetak',
    );
    await expectNoHorizontalOverflow(page);
});

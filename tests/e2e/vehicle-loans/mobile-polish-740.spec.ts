import { expect, test } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { login } from '../helpers';
import {
    apiRequest,
    VEHICLE_LOAN_DASHBOARD_PATH,
    VEHICLE_LOAN_REQUEST_PATH,
} from './helpers';

interface AssignmentOptions {
    units: Array<{ id: number; plate_number: string; vehicle_type: string }>;
}

const EVIDENCE_DIR = resolve(process.cwd(), 'e2e/test-results/v740-evidence');

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

test('request form shows inline validation next to the fields', async ({
    page,
}) => {
    await login(page);
    await page.goto(VEHICLE_LOAN_REQUEST_PATH);

    await page.getByRole('button', { name: 'Kirim Permintaan' }).click();

    await expect(page.locator('#start_at_error')).toHaveText(
        'Isi waktu mulai.',
    );
    await expect(page.locator('#end_at_error')).toHaveText(
        'Isi waktu selesai.',
    );
    await expect(page.locator('#purpose_error')).toHaveText(
        'Isi tujuan perjalanan.',
    );
});

test('request form touch targets are at least 44px at 360px width', async ({
    page,
}) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await login(page);
    await page.goto(VEHICLE_LOAN_REQUEST_PATH);

    for (const id of [
        'start_at_date',
        'start_at_hour',
        'start_at_minute',
        'driver_id',
        'vehicle_unit_id',
    ]) {
        const box = await page.locator(`#${id}`).boundingBox();
        expect(box?.height ?? 0, `${id} height`).toBeGreaterThanOrEqual(44);
        expect(
            (box?.x ?? 0) + (box?.width ?? 0),
            `${id} right edge`,
        ).toBeLessThanOrEqual(361);
    }

    for (const name of ['Simpan Draf', 'Kirim Permintaan']) {
        const box = await page.getByRole('button', { name }).boundingBox();
        expect(box?.height ?? 0, `${name} height`).toBeGreaterThanOrEqual(44);
    }
});

test('resumed draft shows a translated vehicle type, not the raw value', async ({
    page,
}) => {
    await login(page);

    const optionsResponse = await apiRequest(
        page,
        'get',
        '/api/vehicle-loans/assignment-options',
    );
    expect(optionsResponse.ok()).toBeTruthy();
    const options = (await optionsResponse.json()) as AssignmentOptions;
    const unit = options.units[0];

    if (!unit) {
        throw new Error('Vehicle loan assignment options are empty');
    }

    const createResponse = await apiRequest(
        page,
        'post',
        '/api/vehicle-loans',
        {
            data: {
                start_at: new Date(
                    Date.now() + 14 * 24 * 60 * 60 * 1000,
                ).toISOString(),
                end_at: new Date(
                    Date.now() + 14 * 24 * 60 * 60 * 1000 + 3 * 60 * 60 * 1000,
                ).toISOString(),
                purpose: 'E2E tipe unit diterjemahkan',
                vehicle_unit_id: unit.id,
            },
        },
    );
    expect(createResponse.ok()).toBeTruthy();
    const created = (await createResponse.json()) as {
        data?: { id?: number };
        id?: number;
    };
    const draftId = created.data?.id ?? created.id;
    if (!draftId) {
        throw new Error('Draft POST returned no id');
    }

    await page.goto(`${VEHICLE_LOAN_REQUEST_PATH}?draft=${draftId}`);
    const trigger = page.locator('#vehicle_unit_id');
    await expect(trigger).toContainText(unit.plate_number);

    await expect(trigger).not.toContainText('(car)');
    await expect(trigger).not.toContainText('(motorcycle)');
});

test('dashboard failure shows a Retry action and never an epoch date', async ({
    page,
}) => {
    await login(page);
    await page.route('**/api/vehicle-loans?per_page=100', (route) =>
        route.fulfill({
            status: 500,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'E2E dashboard failure' }),
        }),
    );

    await page.goto(VEHICLE_LOAN_DASHBOARD_PATH);

    await expect(page.getByText('Gagal memuat dasbor.')).toBeVisible({
        timeout: 15_000,
    });
    await expect(page.getByRole('button', { name: 'Coba Lagi' })).toBeVisible();
    await expect(page.locator('body')).not.toContainText('1970');
});

test('dashboard empty result shows the empty message, not an error', async ({
    page,
}) => {
    await login(page);
    await page.route('**/api/vehicle-loans?per_page=100', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ data: [] }),
        }),
    );

    await page.goto(VEHICLE_LOAN_DASHBOARD_PATH);

    await expect(
        page.getByText('Belum ada permintaan peminjaman.'),
    ).toBeVisible();
    await expect(page.getByText('Gagal memuat dasbor.')).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText('1970');
});

test('my-approvals tabs and actions use Indonesian labels', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page);
    await page.goto('/my-approvals');

    for (const name of ['Menunggu', 'Disetujui', 'Ditolak', 'Semua']) {
        await expect(page.getByRole('tab', { name })).toBeVisible();
    }

    const tabs = await page.locator('[data-slot="tabs-list"]').boundingBox();
    expect(tabs?.height ?? 0).toBeGreaterThanOrEqual(44);
});

test('captures 360/390 light and dark mobile evidence', async ({ page }) => {
    mkdirSync(EVIDENCE_DIR, { recursive: true });
    await login(page);

    async function applyTheme(theme: 'light' | 'dark') {
        await page.evaluate(
            (value) => localStorage.setItem('appearance', value),
            theme,
        );
        await page.reload();
    }

    const variants: Array<{ width: number; theme: 'light' | 'dark' }> = [
        { width: 360, theme: 'light' },
        { width: 360, theme: 'dark' },
        { width: 390, theme: 'light' },
        { width: 390, theme: 'dark' },
    ];

    for (const { width, theme } of variants) {
        await page.setViewportSize({ width, height: 844 });
        await page.goto(VEHICLE_LOAN_REQUEST_PATH);
        await applyTheme(theme);
        await expect(page.locator('#purpose')).toBeVisible();
        await page.screenshot({
            path: `${EVIDENCE_DIR}/request-${width}-${theme}.png`,
            fullPage: true,
        });
    }

    await page.route('**/api/vehicle-loans?per_page=100', (route) =>
        route.fulfill({
            status: 500,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'E2E dashboard failure' }),
        }),
    );

    for (const theme of ['light', 'dark'] as const) {
        await page.setViewportSize({ width: 390, height: 844 });

        await page.goto('/my-approvals');
        await applyTheme(theme);
        await expect(page.getByRole('tab', { name: 'Menunggu' })).toBeVisible();
        await page.screenshot({
            path: `${EVIDENCE_DIR}/my-approvals-390-${theme}.png`,
            fullPage: true,
        });

        await page.goto(VEHICLE_LOAN_DASHBOARD_PATH);
        await applyTheme(theme);
        await expect(page.getByText('Gagal memuat dasbor.')).toBeVisible({
            timeout: 15_000,
        });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/dashboard-error-390-${theme}.png`,
            fullPage: true,
        });
    }
});

import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import {
    DEFAULT_E2E_EMAIL,
    DEFAULT_E2E_PASSWORD,
    E2E_DELEGATE_EMAIL,
    expectResponseOk,
    login,
} from '../helpers';
import { apiRequest } from './helpers';

const SCREENSHOT_DIR =
    process.env.V737_SCREENSHOT_DIR ?? '/tmp/opencode/v737-screens';

interface AssignmentOptions {
    drivers: Array<{ id: number; license_expiry: string | null }>;
    units: Array<{ id: number }>;
}

interface PendingLoan {
    id: number;
    code: string;
    driverId: number;
    unitId: number;
}

async function createPendingLoanWithAssignment(
    page: Page,
    dayOffset: number,
): Promise<PendingLoan> {
    const optionsResponse = await apiRequest(
        page,
        'get',
        '/api/vehicle-loans/assignment-options',
    );
    expect(optionsResponse.ok()).toBeTruthy();
    const options = (await optionsResponse.json()) as AssignmentOptions;

    const start = new Date(Date.now() + (45 + dayOffset) * 24 * 60 * 60 * 1000);
    start.setHours(9, 0, 0, 0);
    const end = new Date(start.getTime() + 2 * 60 * 60 * 1000);

    const driver =
        options.drivers.find(
            (item) =>
                !item.license_expiry || new Date(item.license_expiry) > start,
        ) ?? options.drivers[0];
    const unit = options.units[dayOffset % options.units.length];

    if (!driver || !unit) {
        throw new Error('No vehicle driver/unit available for rejection test');
    }

    const create = await apiRequest(page, 'post', '/api/vehicle-loans', {
        data: {
            start_at: start.toISOString(),
            end_at: end.toISOString(),
            purpose: 'Perjalanan dinas verifikasi penolakan',
            driver_id: driver.id,
            vehicle_unit_id: unit.id,
        },
    });
    expect(create.ok()).toBeTruthy();
    const created = (await create.json()) as {
        data?: { id?: number; code?: string };
        id?: number;
        code?: string;
    };
    const id = created.data?.id ?? created.id;
    const code = created.data?.code ?? created.code;
    if (!id || !code) {
        throw new Error('Vehicle loan creation did not return id/code');
    }

    const submit = await apiRequest(
        page,
        'post',
        `/api/vehicle-loans/${id}/submit`,
    );
    expect(submit.ok()).toBeTruthy();

    return { id, code, driverId: driver.id, unitId: unit.id };
}

async function rejectVehicleLoanAsApprover(
    page: Page,
    width: number,
): Promise<void> {
    await page.context().clearCookies();
    await login(page, E2E_DELEGATE_EMAIL, DEFAULT_E2E_PASSWORD, {
        requireDashboard: false,
    });
    const loan = await createPendingLoanWithAssignment(
        page,
        width === 390 ? 1 : 0,
    );

    await page.context().clearCookies();
    await login(page, DEFAULT_E2E_EMAIL, DEFAULT_E2E_PASSWORD, {
        requireDashboard: false,
    });

    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));

    const inboxResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/my-approvals') &&
            response.request().method() === 'GET',
    );
    await page.goto('/my-approvals');
    await expectResponseOk(await inboxResponse);

    const card = page
        .locator('[data-slot="card"]')
        .filter({ hasText: loan.code })
        .first();
    await expect(card).toBeVisible({ timeout: 15000 });
    await card.getByRole('button', { name: 'Tolak', exact: true }).click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await expect(
        dialog.getByRole('heading', { name: 'Tolak Permintaan' }),
    ).toBeVisible();

    await expect(dialog.getByText('Review penugasan kendaraan')).toHaveCount(0);
    await expect(dialog.getByLabel('Pengemudi')).toHaveCount(0);
    await expect(dialog.getByLabel('Unit kendaraan')).toHaveCount(0);

    mkdirSync(SCREENSHOT_DIR, { recursive: true });
    await page.screenshot({
        path: `${SCREENSHOT_DIR}/reject-${width}.png`,
        fullPage: true,
    });

    const assignmentRequests: string[] = [];
    page.on('request', (request) => {
        if (request.url().includes('/review-assignment')) {
            assignmentRequests.push(request.url());
        }
    });

    await dialog
        .getByLabel(/Komentar/)
        .fill('Jadwal unit bentrok dengan pemesanan lain.');

    const rejectResponse = page.waitForResponse(
        (response) =>
            response.url().endsWith('/reject') &&
            response.request().method() === 'POST',
    );
    await dialog
        .getByRole('button', { name: 'Konfirmasi Penolakan', exact: true })
        .click();
    await expectResponseOk(await rejectResponse);
    await expect(dialog).not.toBeVisible();

    expect(assignmentRequests).toHaveLength(0);

    const detail = await apiRequest(
        page,
        'get',
        `/api/vehicle-loans/${loan.id}`,
    );
    expect(detail.ok()).toBeTruthy();
    const detailBody = (await detail.json()) as {
        data?: {
            status?: string;
            driver_id?: number;
            vehicle_unit_id?: number;
        };
    };
    expect(detailBody.data?.status).toBe('rejected');
    expect(detailBody.data?.driver_id).toBe(loan.driverId);
    expect(detailBody.data?.vehicle_unit_id).toBe(loan.unitId);
}

test.describe('Vehicle loan rejection at 360px (Android touch)', () => {
    test.use({
        locale: 'id-ID',
        viewport: { width: 360, height: 800 },
        hasTouch: true,
        isMobile: true,
    });

    test('rejects without assignment fields or assignment update', async ({
        page,
    }) => {
        await rejectVehicleLoanAsApprover(page, 360);
    });
});

test.describe('Vehicle loan rejection at 390px (Android touch)', () => {
    test.use({
        locale: 'id-ID',
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
    });

    test('rejects without assignment fields or assignment update', async ({
        page,
    }) => {
        await rejectVehicleLoanAsApprover(page, 390);
    });
});

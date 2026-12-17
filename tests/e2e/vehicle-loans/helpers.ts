import { APIRequestContext, Page, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { approveApprovableAsDelegate, expectResponseOk } from '../helpers';

const enPage = (
    JSON.parse(
        readFileSync(resolve(process.cwd(), 'lang/en.json'), 'utf8'),
    ) as {
        vehicle_loan_page: Record<string, string>;
    }
).vehicle_loan_page;

export const VEHICLE_LOAN_REQUEST_PATH = '/vehicle-loans/request';
export const VEHICLE_LOAN_PICKUP_PATH = '/vehicle-loans/pickup';
export const VEHICLE_LOAN_RETURN_PATH = '/vehicle-loans/return';
export const VEHICLE_LOAN_SECURITY_PATH = '/vehicle-loans/security';
export const VEHICLE_LOAN_DASHBOARD_PATH = '/vehicle-loans/dashboard';
export const VEHICLE_LOAN_QR_CODES_PATH = '/vehicle-loans/qr-codes';

/**
 * Fill and submit the vehicle-loan request form through the UI.
 * Uses datetime-local inputs so the browser sends a local datetime string;
 * the backend normalizes it to UTC in FormRequest::prepareForValidation().
 */
export async function submitVehicleLoanRequest(
    page: Page,
    purpose = 'E2E perjalanan dinas',
): Promise<string> {
    await page.goto(VEHICLE_LOAN_REQUEST_PATH);

    const startDate = page.locator('#start_at_date');
    const endDate = page.locator('#end_at_date');
    await expect(startDate).toBeVisible();
    await expect(endDate).toBeVisible();

    const tomorrow = new Date(Date.now() + 24 * 60 * 60 * 1000);
    const dayAfter = new Date(tomorrow.getTime() + 3 * 60 * 60 * 1000);

    await pickVehicleLoanDate(page, 'start_at', tomorrow);
    await pickVehicleLoanTime(page, 'start_at', '08:00');
    await pickVehicleLoanDate(page, 'end_at', dayAfter);
    await pickVehicleLoanTime(page, 'end_at', '11:00');
    await page.locator('#purpose').fill(purpose);

    const createResponsePromise = page.waitForResponse(
        (response) =>
            /\/api\/vehicle-loans(?:\?|$)/.test(response.url()) &&
            response.request().method() === 'POST',
    );
    const submitResponsePromise = page.waitForResponse(
        (response) =>
            /\/api\/vehicle-loans\/[^/]+\/submit(?:\?|$)/.test(
                response.url(),
            ) && response.request().method() === 'POST',
    );

    await page
        .getByRole('button', { name: enPage.request.submit_button })
        .click();

    const createResponse = await createResponsePromise;
    await expectResponseOk(createResponse);
    const submitResponse = await submitResponsePromise;
    await expectResponseOk(submitResponse);

    const createBody = (await createResponse.json()) as {
        data?: { id?: number; ulid?: string };
        id?: number;
        ulid?: string;
    };
    let ulid = createBody.data?.ulid ?? createBody.ulid;
    if (!ulid) {
        const submitBody = (await submitResponse.json()) as {
            data?: { id?: number; ulid?: string };
            id?: number;
            ulid?: string;
        };
        ulid = submitBody.data?.ulid ?? submitBody.ulid;
    }
    if (!ulid) throw new Error('Vehicle loan POST returned no ulid');

    await page.waitForURL(/\/vehicle-loans\/my/);

    return ulid;
}

export const CHUNKED_PHOTO_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    'base64',
);

export const CHUNKED_PHOTO_VIEWPORTS = [
    { label: '390', width: 390, height: 844 },
    { label: '1280', width: 1280, height: 800 },
];

export function waitForChunkedUploadComplete(page: Page) {
    return page.waitForResponse(
        (response) =>
            /\/api\/uploads\/[^/]+\/complete$/.test(response.url()) &&
            response.request().method() === 'POST',
    );
}

export async function uploadPhotoToken(
    page: Page,
    purpose: string,
    photo: { name: string; mimeType: string; buffer: Buffer },
): Promise<string> {
    const init = await apiRequest(page, 'post', '/api/uploads', {
        data: {
            purpose,
            file_name: photo.name,
            file_size: photo.buffer.length,
        },
    });
    expect(init.ok()).toBeTruthy();
    const uploadId = ((await init.json()) as { data: { upload_id: string } })
        .data.upload_id;

    const chunk = await apiRequest(
        page,
        'put',
        `/api/uploads/${uploadId}/chunks/0`,
        {
            multipart: {
                chunk: {
                    name: photo.name,
                    mimeType: photo.mimeType,
                    buffer: photo.buffer,
                },
            },
        },
    );
    expect(chunk.ok()).toBeTruthy();

    const complete = await apiRequest(
        page,
        'post',
        `/api/uploads/${uploadId}/complete`,
    );
    expect(complete.ok()).toBeTruthy();

    return uploadId;
}

export async function apiRequest(
    page: Page,
    method: 'get' | 'post' | 'put',
    path: string,
    options: Record<string, unknown> = {},
): Promise<Awaited<ReturnType<APIRequestContext['get']>>> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) throw new Error('api_token missing from browser localStorage');

    const headers = {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
        ...(options.headers as Record<string, string> | undefined),
    };

    const request = page.context().request;
    if (method === 'get') return request.get(path, { ...options, headers });
    if (method === 'put') return request.put(path, { ...options, headers });

    return request.post(path, { ...options, headers });
}

export async function seedApprovedLoan(page: Page): Promise<string> {
    const response = await apiRequest(page, 'post', '/api/vehicle-loans', {
        data: {
            start_at: new Date(
                Date.now() + 30 * 24 * 60 * 60 * 1000,
            ).toISOString(),
            end_at: new Date(
                Date.now() + 30 * 24 * 60 * 60 * 1000 + 3 * 60 * 60 * 1000,
            ).toISOString(),
            purpose: 'E2ESeed pinjaman disetujui',
        },
    });
    expect(response.ok()).toBeTruthy();
    const payload = (await response.json()) as {
        data?: { id?: number; ulid?: string };
        id?: number;
        ulid?: string;
    };
    const id = payload.data?.id ?? payload.id;
    const ulid = payload.data?.ulid ?? payload.ulid;
    if (!id || !ulid) {
        throw new Error('Failed to seed approved loan: no id/ulid returned');
    }

    const flowResponse = await apiRequest(page, 'get', '/api/approval-flows');
    expect(flowResponse.ok()).toBeTruthy();
    const flows = (await flowResponse.json()) as {
        data?: Array<{ id: number; code: string }>;
    };
    const flow = flows.data?.find(
        (item) => item.code === 'vehicle_loan_default',
    );
    if (!flow) throw new Error('vehicle_loan_default flow not found');

    // Submit the draft first so the real approval engine creates the request;
    // then approve it via My Approvals API.
    const submit = await apiRequest(
        page,
        'post',
        `/api/vehicle-loans/${ulid}/submit`,
    );
    expect(submit.ok()).toBeTruthy();

    await approveApprovableAsDelegate(
        page,
        id,
        'E2ESeed approved',
        'App\\Models\\VehicleLoan',
    );

    const afterFirst = await apiRequest(
        page,
        'get',
        `/api/vehicle-loans/${ulid}`,
    );
    const afterFirstBody = (await afterFirst.json()) as {
        data?: { status?: string };
        status?: string;
    };
    if (
        (afterFirstBody.data?.status ?? afterFirstBody.status) === 'in_progress'
    ) {
        await approveApprovableAsDelegate(
            page,
            id,
            'E2ESeed approved final',
            'App\\Models\\VehicleLoan',
        );
    }

    await expect
        .poll(
            async () => {
                const check = await apiRequest(
                    page,
                    'get',
                    `/api/vehicle-loans/${ulid}`,
                );
                if (!check.ok()) {
                    return undefined;
                }
                const detail = (await check.json()) as {
                    data?: { status?: string };
                    status?: string;
                };
                return detail.data?.status ?? detail.status;
            },
            {
                message: `Seeded loan ${ulid} did not reach approved status`,
                timeout: 5000,
                intervals: [250],
            },
        )
        .toBe('approved');
    return ulid;
}

export async function pickVehicleLoanDate(
    page: Page,
    fieldId: 'start_at' | 'end_at',
    date: Date,
): Promise<void> {
    const trigger = page.locator(`#${fieldId}_date`);
    await trigger.click();

    const iso = [
        date.getFullYear(),
        String(date.getMonth() + 1).padStart(2, '0'),
        String(date.getDate()).padStart(2, '0'),
    ].join('-');
    await page.locator(`button[data-date="${iso}"]`).first().click();

    await expect(trigger).not.toContainText(/Pick a date|Pilih tanggal/);
}

export async function pickVehicleLoanTime(
    page: Page,
    fieldId: 'start_at' | 'end_at',
    time: string,
): Promise<void> {
    const [hour, minute] = time.split(':');
    const hourTrigger = page.locator(`#${fieldId}_hour`);
    await hourTrigger.click();
    await page.getByRole('option', { name: hour, exact: true }).click();
    await expect(hourTrigger).toContainText(hour);

    const minuteTrigger = page.locator(`#${fieldId}_minute`);
    await minuteTrigger.click();
    await page.getByRole('option', { name: minute, exact: true }).click();
    await expect(minuteTrigger).toContainText(minute);
}

/** Upload a tiny valid PNG via the file input, then submit the form. */
export async function submitVehicleLoanPickup(
    page: Page,
    loanCode?: string,
): Promise<void> {
    await page.goto(VEHICLE_LOAN_PICKUP_PATH);

    const loadResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/vehicle-loans/pickup-queue') &&
            response.request().method() === 'GET',
    );
    await page
        .getByRole('button', {
            name: new RegExp(enPage.pickup.load_button, 'i'),
        })
        .click();
    await expectResponseOk(await loadResponse);

    const loanSelect = page.locator('#loan');
    await expect(loanSelect).toBeVisible();
    await loanSelect.click();
    const option = loanCode
        ? page.getByRole('option').filter({ hasText: loanCode }).first()
        : page.getByRole('option').first();
    await expect(option).toBeVisible();
    await option.click();
    await expect(loanSelect).toContainText(/VL-/);
    await expect(page.getByText(`${enPage.detail.purpose}:`)).toBeVisible();

    const selfieComplete = waitForChunkedUploadComplete(page);
    await page.locator('#selfie').setInputFiles({
        name: 'selfie.png',
        mimeType: 'image/png',
        buffer: Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            'base64',
        ),
    });
    await expectResponseOk(await selfieComplete);

    const responsePromise = page.waitForResponse(
        (response) =>
            response.url().includes('/api/vehicle-loans/') &&
            response.url().includes('/pickups') &&
            response.request().method() === 'POST',
    );
    await page
        .getByRole('button', { name: enPage.pickup.submit_button })
        .click();
    await expectResponseOk(await responsePromise);
}

export async function seedHandedOverPickup(page: Page): Promise<string> {
    await seedApprovedLoan(page);

    const loans = await apiRequest(
        page,
        'get',
        '/api/vehicle-loans?status=approved&per_page=50',
    );
    expect(loans.ok()).toBeTruthy();
    const loanPayload = (await loans.json()) as {
        data?: Array<{ id: number; ulid: string }>;
    };
    const loanUlid = loanPayload.data?.[0]?.ulid;
    if (!loanUlid) {
        throw new Error('No approved loan available for pickup seed');
    }

    return seedHandedOverPickupForLoan(page, loanUlid);
}

export async function seedHandedOverPickupForLoan(
    page: Page,
    loanUlid: string,
): Promise<string> {
    const png = {
        name: 'selfie.png',
        mimeType: 'image/png',
        buffer: Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            'base64',
        ),
    };

    const selfieUploadId = await uploadPhotoToken(
        page,
        'vehicle_loan_selfie',
        png,
    );
    const pickup = await apiRequest(
        page,
        'post',
        `/api/vehicle-loans/${loanUlid}/pickups`,
        {
            multipart: {
                photo_mode: 'with_driver',
                selfie_upload_id: selfieUploadId,
            },
        },
    );
    expect(pickup.ok()).toBeTruthy();
    const pickupPayload = (await pickup.json()) as {
        id?: number;
        ulid?: string;
    };
    if (!pickupPayload.ulid) {
        throw new Error('Pickup seed failed: no ulid returned');
    }

    const handover = await apiRequest(
        page,
        'post',
        `/api/vehicle-loans/pickups/${pickupPayload.ulid}/handover`,
    );
    expect(handover.ok()).toBeTruthy();

    return pickupPayload.ulid;
}

export async function submitVehicleLoanReturn(page: Page): Promise<void> {
    await page.goto(VEHICLE_LOAN_RETURN_PATH);

    const loadResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/vehicle-loans/my') &&
            response.request().method() === 'GET',
    );
    await page
        .getByRole('button', {
            name: new RegExp(enPage.return.load_button, 'i'),
        })
        .click();
    await expectResponseOk(await loadResponse);

    const pickupSelect = page.locator('#pickup');
    await expect(pickupSelect).toBeVisible();
    await pickupSelect.click();
    const firstOption = page.getByRole('option').first();
    await expect(firstOption).toBeVisible();
    await firstOption.click();
    await expect(pickupSelect).toContainText(/VL-/);

    const png = {
        name: 'bukti.png',
        mimeType: 'image/png',
        buffer: Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            'base64',
        ),
    };
    const handoverComplete = waitForChunkedUploadComplete(page);
    await page.locator('#handover').setInputFiles(png);
    await expectResponseOk(await handoverComplete);

    const conditionComplete = waitForChunkedUploadComplete(page);
    await page
        .locator('#condition')
        .setInputFiles({ ...png, name: 'kondisi.png' });
    await expectResponseOk(await conditionComplete);

    const responsePromise = page.waitForResponse(
        (response) =>
            response.url().includes('/returns') &&
            response.request().method() === 'POST',
    );
    await page
        .getByRole('button', { name: enPage.return.submit_button })
        .click();
    await expectResponseOk(await responsePromise);
}

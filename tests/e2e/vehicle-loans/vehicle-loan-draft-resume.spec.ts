import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { DEFAULT_E2E_EMAIL, expectResponseOk, login } from '../helpers';
import { apiRequest } from './helpers';

const enLang = JSON.parse(
    readFileSync(resolve(process.cwd(), 'lang/en.json'), 'utf8'),
) as {
    crud_toast: Record<string, string>;
    shell: Record<string, string>;
    vehicle_loan_page: Record<string, Record<string, string>>;
};

const pageText = enLang.vehicle_loan_page;
const crudToast = enLang.crud_toast;
const shellText = enLang.shell;

interface AssignmentOptions {
    drivers: Array<{ id: number; name: string }>;
    units: Array<{ id: number; plate_number: string }>;
}

interface LoanPayload {
    data?: { id?: number; ulid?: string };
    id?: number;
    ulid?: string;
}

interface LoanDetail {
    data: {
        id: number;
        ulid: string;
        status: string;
        purpose: string | null;
        driver_id: number | null;
        vehicle_unit_id: number | null;
    };
}

function pad(value: number): string {
    return String(value).padStart(2, '0');
}

async function createDraft(
    page: Page,
    overrides: Record<string, unknown> = {},
): Promise<{ id: number; ulid: string; start: Date; end: Date }> {
    const start = new Date(Date.now() + 120 * 24 * 60 * 60 * 1000);
    start.setMinutes(0, 0, 0);
    const end = new Date(start.getTime() + 3 * 60 * 60 * 1000);

    const response = await apiRequest(page, 'post', '/api/vehicle-loans', {
        data: {
            start_at: start.toISOString(),
            end_at: end.toISOString(),
            purpose: 'E2E draf lanjutan kendaraan',
            ...overrides,
        },
    });

    expect(response.ok()).toBeTruthy();
    const payload = (await response.json()) as LoanPayload;
    const id = payload.data?.id ?? payload.id;
    const ulid = payload.data?.ulid ?? payload.ulid;

    if (!id || !ulid) {
        throw new Error('Vehicle loan draft POST returned no id/ulid');
    }

    return { id, ulid, start, end };
}

async function fetchLoan(
    page: Page,
    key: string,
): Promise<LoanDetail['data']> {
    const response = await apiRequest(page, 'get', `/api/vehicle-loans/${key}`);
    expect(response.ok()).toBeTruthy();
    const payload = (await response.json()) as LoanDetail;

    return payload.data;
}

test.describe('Vehicle loan draft resume', () => {
    test.use({ locale: 'en-US' });

    test.beforeEach(async ({ page }) => {
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
    });

    test('continues a draft with persisted schedule, purpose, and assignment', async ({
        page,
    }) => {
        const optionsResponse = await apiRequest(
            page,
            'get',
            '/api/vehicle-loans/assignment-options',
        );
        expect(optionsResponse.ok()).toBeTruthy();
        const options = (await optionsResponse.json()) as AssignmentOptions;
        const driver = options.drivers[0];
        const unit = options.units[0];

        if (!driver || !unit) {
            throw new Error('Vehicle loan assignment options are empty');
        }

        const purpose = 'E2E lanjutkan draf lengkap';
        const { ulid, start } = await createDraft(page, {
            purpose,
            driver_id: driver.id,
            vehicle_unit_id: unit.id,
        });

        await page.goto(`/vehicle-loans/${ulid}`);
        const continueLink = page.getByRole('link', {
            name: pageText.detail_page.action_request,
        });
        await expect(continueLink).toBeVisible();
        await continueLink.click();

        await expect(page).toHaveURL(
            new RegExp(`/vehicle-loans/request\\?draft=${ulid}$`),
        );
        await expect(page.locator('#purpose')).toHaveValue(purpose);
        await expect(page.locator('#start_at_date')).not.toHaveText(
            pageText.date_placeholder,
        );
        await expect(page.locator('#start_at_hour')).toHaveText(
            pad(start.getHours()),
        );
        await expect(page.locator('#start_at_minute')).toHaveText(
            pad(start.getMinutes()),
        );
        await expect(page.locator('#driver_id')).toContainText(driver.name);
        await expect(page.locator('#vehicle_unit_id')).toContainText(
            unit.plate_number,
        );
    });

    test('saves and submits edits against the same draft without duplicates', async ({
        page,
    }) => {
        const purpose = 'E2E draf identitas tetap';
        const { id, ulid } = await createDraft(page, { purpose });

        await page.goto(`/vehicle-loans/request?draft=${ulid}`);
        await expect(page.locator('#purpose')).toHaveValue(purpose);

        const editedPurpose = 'E2E draf identitas tetap diperbarui';
        await page.locator('#purpose').fill(editedPurpose);

        const saveResponsePromise = page.waitForResponse(
            (response) =>
                response.url().endsWith(`/api/vehicle-loans/${ulid}`) &&
                response.request().method() === 'PUT',
        );
        await page
            .getByRole('button', {
                name: pageText.request.save_draft_button,
            })
            .click();
        const saveResponse = await saveResponsePromise;
        await expectResponseOk(saveResponse);

        const saved = await fetchLoan(page, ulid);
        expect(saved.id).toBe(id);
        expect(saved.purpose).toBe(editedPurpose);
        expect(saved.status).toBe('draft');

        await page.goto('/vehicle-loans/dashboard');
        await page.goto(`/vehicle-loans/request?draft=${ulid}`);
        await expect(page.locator('#purpose')).toHaveValue(editedPurpose);

        const submitPurpose = 'E2E draf identitas tetap dikirim';
        await page.locator('#purpose').fill(submitPurpose);

        const submitResponsePromise = page.waitForResponse(
            (response) =>
                response.url().endsWith(`/api/vehicle-loans/${ulid}/submit`) &&
                response.request().method() === 'POST',
        );
        await page
            .getByRole('button', {
                name: pageText.request.submit_button,
            })
            .click();
        await expectResponseOk(await submitResponsePromise);

        const submitted = await fetchLoan(page, ulid);
        expect(submitted.id).toBe(id);
        expect(submitted.status).toBe('pending');
        expect(submitted.purpose).toBe(submitPurpose);

        const mineResponse = await apiRequest(
            page,
            'get',
            '/api/vehicle-loans?mine=1&per_page=100',
        );
        expect(mineResponse.ok()).toBeTruthy();
        const mine = (await mineResponse.json()) as {
            data?: Array<{ id: number; purpose: string | null }>;
        };
        const matches = (mine.data ?? []).filter(
            (loan) => loan.purpose === submitPurpose,
        );
        expect(matches).toHaveLength(1);
        expect(matches[0]?.id).toBe(id);
    });

    test('leaving the resumed form without saving keeps the draft unchanged', async ({
        page,
    }) => {
        const purpose = 'E2E draf tidak berubah';
        const { id, ulid } = await createDraft(page, { purpose });

        await page.goto(`/vehicle-loans/request?draft=${ulid}`);
        await expect(page.locator('#purpose')).toHaveValue(purpose);

        await page
            .locator('#purpose')
            .fill('E2E perubahan yang tidak disimpan');
        await page.goto('/vehicle-loans/dashboard');
        await page.goto(`/vehicle-loans/request?draft=${ulid}`);

        await expect(page.locator('#purpose')).toHaveValue(purpose);

        const loan = await fetchLoan(page, ulid);
        expect(loan.id).toBe(id);
        expect(loan.status).toBe('draft');
        expect(loan.purpose).toBe(purpose);
    });

    test('a failed draft load shows a retryable error instead of a blank form', async ({
        page,
    }) => {
        const purpose = 'E2E draf gagal dimuat';
        const { ulid } = await createDraft(page, { purpose });
        const draftUrl = `**/api/vehicle-loans/${ulid}`;

        await page.route(draftUrl, async (route) => {
            await route.fulfill({
                status: 500,
                contentType: 'application/json',
                body: JSON.stringify({ message: 'Draft load failed' }),
            });
        });

        await page.goto(`/vehicle-loans/request?draft=${ulid}`);

        const loadError = crudToast.load_failed.replace(
            '{entity}',
            pageText.request.title,
        );
        await expect(page.getByText(loadError, { exact: true })).toBeVisible();
        await expect(page.locator('#purpose')).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: shellText.refresh }),
        ).toBeVisible();

        await page.unroute(draftUrl);

        const retryResponse = page.waitForResponse(
            (response) =>
                response.url().endsWith(`/api/vehicle-loans/${ulid}`) &&
                response.request().method() === 'GET',
        );
        await page.getByRole('button', { name: shellText.refresh }).click();
        await expectResponseOk(await retryResponse);
        await expect(page.locator('#purpose')).toHaveValue(purpose);
    });

    test('resumed draft stays inside 360px and 390px viewports', async ({
        page,
    }) => {
        const purpose = 'E2E draf viewport ponsel';
        const { ulid } = await createDraft(page, { purpose });

        for (const width of [360, 390]) {
            await page.setViewportSize({ width, height: 844 });
            await page.goto(`/vehicle-loans/request?draft=${ulid}`);

            await expect(page.locator('#purpose')).toHaveValue(purpose);
            await expect(page.locator('#start_at_date')).toBeVisible();
            await expect(page.locator('#end_at_date')).toBeVisible();

            const pageOverflow = await page.evaluate(
                () => document.documentElement.scrollWidth > window.innerWidth,
            );
            expect(pageOverflow).toBe(false);
        }
    });
});

import { expect, test, type Page } from '@playwright/test';
import {
    DEFAULT_E2E_EMAIL,
    DEFAULT_E2E_PASSWORD,
    expectResponseOk,
    login,
} from '../helpers';

/**
 * T8B-BI2 (#1654): E2E Scheduled Pivot BI di `/reports/pivot-builder`.
 *
 * Jadwal demo (`Ringkasan Penjualan Harian`, `Evaluasi Jurnal Bulanan`) berasal dari
 * `DemoCustomFieldPivotSeeder`. Jadwal yang dibuat test dibersihkan lewat API di `afterEach`.
 */

const PAGE_PATH = '/reports/pivot-builder';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };
const SCHEDULE_NAME = 'Rekap Harian Penjualan Cabang Pusat';
const ULID_PATTERN = /^[0-9a-hjkmnp-tv-z]{26}$/i;

const createdScheduleUlids: string[] = [];

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

async function loginApiToken(
    page: Page,
    email: string,
    password: string,
): Promise<string> {
    const response = await page.context().request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email, password },
    });
    expect(
        response.ok(),
        `login ${email} -> ${response.status()}`,
    ).toBeTruthy();

    return ((await response.json()) as { token: string }).token;
}

test.afterEach(async ({ page }) => {
    if (createdScheduleUlids.length === 0) {
        return;
    }

    const token = await loginApiToken(
        page,
        DEFAULT_E2E_EMAIL,
        DEFAULT_E2E_PASSWORD,
    );

    for (const ulid of createdScheduleUlids.splice(0)) {
        const response = await page.request.delete(
            `/api/pivot-schedules/${ulid}`,
            {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${token}`,
                },
            },
        );
        expect(
            [204, 404],
            `DELETE /api/pivot-schedules/${ulid} -> ${response.status()}`,
        ).toContain(response.status());
    }
});

function pathOf(url: string): string {
    return new URL(url).pathname;
}

function scheduleRow(page: Page, name: string) {
    return page
        .locator('[data-testid="pivot-schedule-row"]')
        .filter({ hasText: name })
        .first();
}

async function gotoPivotBuilder(page: Page): Promise<void> {
    const datasetsResponse = page.waitForResponse(
        (response) =>
            pathOf(response.url()) === '/api/pivot-datasets' &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );
    await page.goto(PAGE_PATH);
    await page.waitForURL(`**${PAGE_PATH}`, { timeout: 15000 });
    await expectResponseOk(await datasetsResponse);
}

async function openSchedulesTab(page: Page): Promise<void> {
    const schedulesResponse = page.waitForResponse(
        (response) =>
            pathOf(response.url()) === '/api/pivot-schedules' &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );
    const branchesResponse = page.waitForResponse(
        (response) =>
            pathOf(response.url()) === '/api/branches' &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );
    const usersResponse = page.waitForResponse(
        (response) =>
            pathOf(response.url()) === '/api/users' &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );

    await page.getByRole('tab', { name: 'Jadwal Pengiriman' }).click();
    await expectResponseOk(await schedulesResponse);
    await expectResponseOk(await branchesResponse);
    await expectResponseOk(await usersResponse);
    await expect(page.getByTestId('pivot-schedules-panel')).toBeVisible();
}

async function openSchedules(page: Page): Promise<void> {
    await gotoPivotBuilder(page);
    await openSchedulesTab(page);
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const sizes = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        innerWidth: window.innerWidth,
    }));

    expect(
        sizes.scrollWidth,
        `scrollWidth ${sizes.scrollWidth} > innerWidth ${sizes.innerWidth} + 1`,
    ).toBeLessThanOrEqual(sizes.innerWidth + 1);
}

async function expectNoRawPaletteClasses(page: Page): Promise<void> {
    const violations = await page.evaluate(() => {
        const palette =
            'slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose';
        const utilities =
            'bg|text|border(?:-[xytrbl])?|ring(?:-offset)?|outline|divide|from|via|to|fill|stroke|decoration|shadow|accent|caret|placeholder';
        const pattern = new RegExp(
            `(?:^|\\s)(?:[\\w-]+:)*(?:${utilities})-(?:${palette})-\\d{2,3}(?:\\/\\d{1,3})?(?=\\s|$)`,
        );
        const found: string[] = [];

        for (const element of Array.from(document.body.querySelectorAll('*'))) {
            const className =
                typeof element.className === 'string' ? element.className : '';

            if (className !== '' && pattern.test(className)) {
                found.push(`${element.tagName}.${className}`);
            }
        }

        return found;
    });

    expect(
        violations,
        `raw palette classes: ${violations.slice(0, 5).join(', ')}`,
    ).toEqual([]);
}

test.describe('Pivot BI scheduled deliveries — desktop 1440x900', () => {
    test.use({ viewport: DESKTOP, colorScheme: 'light' });

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('shows seeded schedules and delivery history in light and dark mode without overflow', async ({
        page,
    }) => {
        await openSchedules(page);

        const seededRow = scheduleRow(page, 'Ringkasan Penjualan Harian');
        await expect(seededRow).toBeVisible();
        await expect(seededRow).toContainText('Penjualan per Status dan Bulan');
        await expect(seededRow).toContainText('Harian');
        await expect(seededRow).toContainText('Kemarin');
        await expect(seededRow).toContainText('CSV');
        await expect(seededRow).toContainText('Aktif');
        await expect(seededRow).toContainText('Jadwal berikutnya');
        await expect(
            scheduleRow(page, 'Evaluasi Jurnal Bulanan'),
        ).toBeVisible();

        const deliveriesResponse = page.waitForResponse(
            (response) =>
                /^\/api\/pivot-schedules\/[0-9a-z]{26}\/deliveries$/i.test(
                    pathOf(response.url()),
                ) && response.request().method() === 'GET',
            { timeout: 30000 },
        );
        await seededRow.getByTestId('pivot-schedule-history').click();
        await expectResponseOk(await deliveriesResponse);

        const historyDialog = page.getByRole('dialog');
        await expect(historyDialog).toBeVisible();
        await expect(historyDialog).toContainText('Riwayat pengiriman');
        await expect(historyDialog).toContainText('Ringkasan Penjualan Harian');

        const deliveryRow = historyDialog
            .locator('[data-testid="pivot-delivery-row"]')
            .first();
        await expect(deliveryRow).toHaveAttribute('data-status', 'delivered');
        await expect(deliveryRow).toContainText('Terkirim');

        await expectNoHorizontalOverflow(page);
        await expectNoRawPaletteClasses(page);

        await page.keyboard.press('Escape');
        await expect(historyDialog).toBeHidden();

        await page.emulateMedia({ colorScheme: 'dark' });
        await gotoPivotBuilder(page);
        expect(
            await page.evaluate(() =>
                document.documentElement.classList.contains('dark'),
            ),
        ).toBe(true);
        await openSchedulesTab(page);
        await expect(seededRow).toBeVisible();
        await expectNoHorizontalOverflow(page);
        await expectNoRawPaletteClasses(page);
    });

    test('creates a schedule, runs it now, downloads the delivery file, and deletes it', async ({
        page,
    }) => {
        await openSchedules(page);
        await page.getByTestId('pivot-schedule-add').click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await dialog.getByTestId('pivot-schedule-name').fill(SCHEDULE_NAME);

        await dialog.getByRole('combobox', { name: 'Definisi pivot' }).click();
        await page
            .getByRole('option', {
                name: 'Penjualan per Status dan Bulan',
                exact: true,
            })
            .click();

        await dialog.getByRole('combobox', { name: 'Scope cabang' }).click();
        await page
            .getByRole('option', { name: 'Kantor Pusat', exact: true })
            .click();

        const recipients = dialog.getByTestId('pivot-schedule-recipients');
        const checkedRecipient = recipients
            .locator('[role="checkbox"][data-state="checked"]')
            .first();
        await expect(checkedRecipient).toBeVisible();
        const adminName = (
            await checkedRecipient.getAttribute('aria-label')
        )?.trim();
        if (!adminName) {
            throw new Error('Recipient checkbox is missing an aria-label');
        }
        const adminRecipient = recipients.getByRole('checkbox', {
            name: adminName,
            exact: true,
        });
        await expect(adminRecipient).toBeChecked();
        await adminRecipient.uncheck();
        await expect(adminRecipient).not.toBeChecked();
        await adminRecipient.check();
        await expect(adminRecipient).toBeChecked();

        const createResponsePromise = page.waitForResponse(
            (response) =>
                pathOf(response.url()) === '/api/pivot-schedules' &&
                response.request().method() === 'POST',
            { timeout: 30000 },
        );
        await dialog.getByTestId('pivot-schedule-save').click();
        const createResponse = await createResponsePromise;
        expect(createResponse.status()).toBe(201);

        const createdBody = (await createResponse.json()) as {
            data: { ulid: string };
        };
        const createdUlid = createdBody.data.ulid;
        expect(createdUlid).toMatch(ULID_PATTERN);
        createdScheduleUlids.push(createdUlid);
        await expect(dialog).toBeHidden();

        const row = scheduleRow(page, SCHEDULE_NAME);
        await expect(row).toBeVisible({ timeout: 15000 });
        await expect(row).toContainText('Kantor Pusat');

        const runResponsePromise = page.waitForResponse(
            (response) =>
                pathOf(response.url()) ===
                    `/api/pivot-schedules/${createdUlid}/run-now` &&
                response.request().method() === 'POST',
            { timeout: 30000 },
        );
        await row.getByTestId('pivot-schedule-run-now').click();
        await expectResponseOk(await runResponsePromise);

        const deliveriesResponse = page.waitForResponse(
            (response) =>
                pathOf(response.url()) ===
                    `/api/pivot-schedules/${createdUlid}/deliveries` &&
                response.request().method() === 'GET',
            { timeout: 30000 },
        );
        await row.getByTestId('pivot-schedule-history').click();
        await expectResponseOk(await deliveriesResponse);

        const historyDialog = page.getByRole('dialog');
        await expect(historyDialog).toBeVisible();
        const deliveredRow = historyDialog
            .locator(
                '[data-testid="pivot-delivery-row"][data-status="delivered"]',
            )
            .first();
        await expect(deliveredRow).toBeVisible({ timeout: 15000 });
        await expect(deliveredRow).toContainText('Terkirim');

        const downloadResponsePromise = page.waitForResponse(
            (response) =>
                pathOf(response.url()).startsWith('/api/pivot-deliveries/') &&
                pathOf(response.url()).endsWith('/download') &&
                response.request().method() === 'GET',
            { timeout: 30000 },
        );
        await deliveredRow.getByTestId('pivot-delivery-download').click();
        const downloadResponse = await downloadResponsePromise;
        expect(downloadResponse.status()).toBe(200);
        expect(downloadResponse.headers()['content-type']).toContain(
            'text/csv',
        );
        expect((await downloadResponse.body()).length).toBeGreaterThan(0);

        await page.keyboard.press('Escape');
        await expect(historyDialog).toBeHidden();

        await row.getByTestId('pivot-schedule-delete').click();
        const confirmDialog = page.getByRole('alertdialog');
        await expect(confirmDialog).toBeVisible();
        await expect(confirmDialog).toContainText(SCHEDULE_NAME);

        const deleteResponsePromise = page.waitForResponse(
            (response) =>
                pathOf(response.url()) ===
                    `/api/pivot-schedules/${createdUlid}` &&
                response.request().method() === 'DELETE',
            { timeout: 30000 },
        );
        await confirmDialog.getByRole('button', { name: 'Hapus' }).click();
        expect((await deleteResponsePromise).status()).toBe(204);
        await expect(row).toBeHidden({ timeout: 15000 });

        const index = createdScheduleUlids.indexOf(createdUlid);
        if (index >= 0) {
            createdScheduleUlids.splice(index, 1);
        }
    });
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`Pivot BI scheduled deliveries — mobile 390x844 (${scheme})`, () => {
        test.use({ viewport: MOBILE, colorScheme: scheme });

        test.beforeEach(async ({ page }) => {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test('renders schedules and schedule dialog without horizontal overflow', async ({
            page,
        }) => {
            await openSchedules(page);
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');

            await expect(
                scheduleRow(page, 'Ringkasan Penjualan Harian'),
            ).toBeVisible();
            await expectNoHorizontalOverflow(page);
            await expectNoRawPaletteClasses(page);

            await page.getByTestId('pivot-schedule-add').click();
            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await expect(
                dialog.getByTestId('pivot-schedule-name'),
            ).toBeVisible();
            await expect(
                dialog.getByRole('combobox', { name: 'Frekuensi' }),
            ).toBeVisible();
            await expectNoHorizontalOverflow(page);
            await expectNoRawPaletteClasses(page);

            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
            await expectNoHorizontalOverflow(page);
        });
    });
}

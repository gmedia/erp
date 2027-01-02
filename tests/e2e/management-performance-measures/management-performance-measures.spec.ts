import { expect, test, type Page, type Response } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const ROUTE = '/reports/income-statement?presentation=psak118';
const REPORT_API = '/api/reports/income-statement';
const MPM_API = '/api/management-performance-measures';
const ULID = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

function collectErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch'))
            return;
        if (text.includes('Download the React DevTools')) return;
        errors.push(`console: ${text}`);
    });
    return errors;
}

async function cleanupMeasure(
    page: Page,
    ulid: string | undefined,
): Promise<void> {
    if (!ulid) return;
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) return;
    const response = await page.request.delete(`${MPM_API}/${ulid}`, {
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
    });
    expect([204, 404]).toContain(response.status());
}

function isPsak118ReportResponse(response: Response): boolean {
    if (response.request().method() !== 'GET') return false;
    const url = new URL(response.url());
    return (
        url.pathname === REPORT_API &&
        url.searchParams.get('presentation') === 'psak118'
    );
}

test.describe('Management-Defined Performance Measures (MPM)', () => {
    test('opens the MPM manager from the PSAK 118 income statement, creates a measure, views it, and deletes it without 404 refetch', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        const notFoundResponses: string[] = [];
        page.on('response', (response) => {
            if (response.status() === 404) {
                notFoundResponses.push(
                    `${response.request().method()} ${response.url()}`,
                );
            }
        });

        const suffix =
            `${Date.now().toString(36)}${Math.floor(Math.random() * 900 + 100)}`.toUpperCase();
        const code = `E2E_MPM_${suffix}`;
        const name = `E2E Measure ${suffix}`;
        let createdUlid: string | undefined;
        let deleted = false;

        try {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });

            const reportLoaded = page.waitForResponse((response) =>
                isPsak118ReportResponse(response),
            );
            await page.goto(ROUTE);
            await expectResponseOk(await reportLoaded);

            await expect(
                page.getByRole('heading', {
                    name: 'Income Statement',
                    level: 1,
                }),
            ).toBeVisible();
            await expect(
                page.getByRole('tab', { name: 'PSAK 118' }),
            ).toHaveAttribute('aria-selected', 'true');

            const manageButton = page.getByTestId('psak118-mpm-manage-button');
            await expect(manageButton).toBeVisible();

            const listLoaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === MPM_API,
            );
            await manageButton.click();
            await expectResponseOk(await listLoaded);

            const dialog = page.getByRole('dialog', {
                name: 'Management-Defined Performance Measures (MPM)',
            });
            await expect(dialog).toBeVisible();

            const accountsLoaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === `${MPM_API}/accounts`,
            );
            await dialog
                .getByRole('button', { name: 'Add MPM', exact: true })
                .click();
            await expectResponseOk(await accountsLoaded);

            await dialog.locator('#mpm-code').fill(code);
            await dialog.locator('#mpm-name').fill(name);
            await dialog
                .locator('#mpm-description')
                .fill(`E2E MPM description ${suffix}`);
            await dialog.locator('#mpm-sort-order').fill('5');
            await dialog.locator('#mpm-adj-label-0').fill('E2E adjustment');

            await dialog
                .getByRole('button', { name: 'Accounts', exact: true })
                .click();
            const accountsPopover = page.locator(
                '[data-slot="popover-content"][data-state="open"]',
            );
            await expect(accountsPopover).toBeVisible();
            const accountRow = accountsPopover
                .locator('label')
                .filter({ has: page.locator('[role="checkbox"]') })
                .first();
            await expect(accountRow).toBeVisible();
            const accountCode = (
                (await accountRow
                    .locator('span.font-mono')
                    .first()
                    .textContent()) ?? ''
            ).trim();
            expect(accountCode).not.toBe('');
            await accountRow.locator('[role="checkbox"]').click();
            await page.keyboard.press('Escape');
            await expect(accountsPopover).toBeHidden();
            await expect(dialog).toBeVisible();
            await expect(
                dialog.getByText(accountCode, { exact: true }).first(),
            ).toBeVisible();

            const createdResponsePromise = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname === MPM_API,
            );
            const listAfterCreate = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === MPM_API,
            );
            const reportAfterCreate = page.waitForResponse((response) =>
                isPsak118ReportResponse(response),
            );
            await dialog
                .getByRole('button', { name: 'Save MPM', exact: true })
                .click();

            const createdResponse = await createdResponsePromise;
            expect(createdResponse.status()).toBe(201);
            const created = (
                (await createdResponse.json()) as { data: { ulid: string } }
            ).data;
            createdUlid = created.ulid;
            expect(created.ulid).toMatch(ULID);
            await expectResponseOk(await listAfterCreate);
            await expectResponseOk(await reportAfterCreate);

            await expect(
                dialog.getByRole('button', { name: 'Add MPM', exact: true }),
            ).toBeVisible();
            await expect(
                dialog.getByText(code, { exact: true }).first(),
            ).toBeVisible();
            await expect(
                dialog.getByText(name, { exact: true }).first(),
            ).toBeVisible();
            await expect(
                dialog.getByText('Active', { exact: true }).first(),
            ).toBeVisible();

            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();

            const section = page.getByTestId('psak118-mpm-section');
            await expect(section).toBeVisible();
            const measureSection = page.getByTestId(`psak118-mpm-${code}`);
            await expect(measureSection).toBeVisible();
            await expect(measureSection).toContainText(name);

            const manageButtonAgain = page.getByTestId(
                'psak118-mpm-manage-button',
            );
            const listReopened = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === MPM_API,
            );
            await manageButtonAgain.click();
            await expectResponseOk(await listReopened);

            const reopenedDialog = page.getByRole('dialog', {
                name: 'Management-Defined Performance Measures (MPM)',
            });
            await expect(reopenedDialog).toBeVisible();

            const measureRow = reopenedDialog
                .locator('div.rounded-lg.border')
                .filter({ hasText: code })
                .first();
            await expect(measureRow).toBeVisible();
            await measureRow
                .getByRole('button', { name: 'Delete', exact: true })
                .click();

            const confirmDialog = page.getByRole('alertdialog', {
                name: 'Delete MPM definition?',
            });
            await expect(confirmDialog).toBeVisible();

            const deleteResponsePromise = page.waitForResponse(
                (response) =>
                    response.request().method() === 'DELETE' &&
                    new URL(response.url()).pathname ===
                        `${MPM_API}/${created.ulid}`,
            );
            const listAfterDelete = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === MPM_API,
            );
            const reportAfterDelete = page.waitForResponse((response) =>
                isPsak118ReportResponse(response),
            );
            await confirmDialog
                .getByRole('button', { name: 'Delete', exact: true })
                .click();

            expect((await deleteResponsePromise).status()).toBe(204);
            deleted = true;
            await expectResponseOk(await listAfterDelete);
            await expectResponseOk(await reportAfterDelete);
            await expect(confirmDialog).toBeHidden();
            await expect(
                reopenedDialog.getByText(code, { exact: true }),
            ).toHaveCount(0);

            await page.keyboard.press('Escape');
            await expect(reopenedDialog).toBeHidden();
            await expect(page.getByTestId(`psak118-mpm-${code}`)).toHaveCount(
                0,
            );

            expect(notFoundResponses).toEqual([]);
            expect(errors).toEqual([]);
        } finally {
            if (!deleted) {
                await cleanupMeasure(page, createdUlid);
            }
        }
    });
});

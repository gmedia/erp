import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { login } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * E2E Proactive Financial Anomaly Guard UI (T8A-PR5b, #1658).
 *
 * Data demo dipulihkan lewat DemoFinancialAnomalyAlertsSeeder sebelum dan sesudah
 * setiap skenario agar status keempat peringatan deterministik dan pengulangan
 * tetap idempoten.
 */

const PAGE_URL = '/anomaly-alerts';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };
const RESOLUTION_NOTE =
    'Tindak lanjut verifikasi tagihan ganda bersama tim utang usaha.';

function resetDemo(): void {
    const php = [
        `\\App\\Models\\FinancialAnomalyAlert::query()->delete();`,
        `\\Illuminate\\Support\\Facades\\Artisan::call('db:seed', ['--class' => \\Database\\Seeders\\DemoFinancialAnomalyAlertsSeeder::class, '--force' => true]);`,
    ].join('\n');
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { stdio: 'ignore' },
    );
}

async function preparePage(page: Page): Promise<void> {
    resetDemo();
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openAnomalyAlerts(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/anomaly-alerts' &&
            response.request().method() === 'GET',
    );
    await page.goto(PAGE_URL);
    expect((await listResponse).status()).toBe(200);
    await expect(
        page.getByRole('heading', {
            level: 1,
            name: 'Financial Anomaly Alerts',
        }),
    ).toBeVisible();
    await expect(page.getByTestId('anomaly-kpi-open-value')).toHaveText('1');
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const fits = await page.evaluate(
        () =>
            document.documentElement.scrollWidth <= window.innerWidth + 1,
    );
    expect(fits, 'no horizontal overflow at 390x844').toBe(true);

    const list = page.getByTestId('mobile-card-list');
    if ((await list.count()) > 0) {
        const listOverflow = await list.evaluate(
            (element) => element.scrollWidth - element.clientWidth,
        );
        expect(listOverflow, 'mobile card list fits viewport').toBeLessThanOrEqual(
            1,
        );
    }
}

async function selectFilter(
    page: Page,
    fieldIndex: number,
    optionName: string,
    queryParam: string,
    queryValue: string,
): Promise<void> {
    const responsePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            url.pathname === '/api/anomaly-alerts' &&
            response.request().method() === 'GET' &&
            url.searchParams.get(queryParam) === queryValue
        );
    });

    await page.getByTestId('filter-button').click();
    const dialog = page.getByRole('dialog', { name: 'Filters' });
    await dialog.getByRole('combobox').nth(fieldIndex).click();
    await page.getByRole('option', { name: optionName, exact: true }).click();
    await dialog.getByRole('button', { name: 'Apply Filters' }).click();
    expect((await responsePromise).status()).toBe(200);
}

async function resetFilters(page: Page): Promise<void> {
    const responsePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            url.pathname === '/api/anomaly-alerts' &&
            response.request().method() === 'GET' &&
            !url.searchParams.has('status') &&
            !url.searchParams.has('severity') &&
            !url.searchParams.has('rule_code')
        );
    });

    await page.getByTestId('filter-button').click();
    await page
        .getByRole('dialog', { name: 'Filters' })
        .getByRole('button', { name: 'Clear All' })
        .click();
    expect((await responsePromise).status()).toBe(200);
}

async function openRowDetail(page: Page, ruleLabel: string): Promise<void> {
    const row = page.getByRole('row').filter({ hasText: ruleLabel });
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Actions' }).click();
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
    const dialog = page.getByTestId('anomaly-alert-detail-dialog');
    await expect(dialog).toBeVisible();

    return dialog;
}

test.afterEach(async () => {
    resetDemo();
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`Anomaly Alerts desktop 1440x900 (${scheme})`, () => {
        test.use({ viewport: DESKTOP, colorScheme: scheme });

        test.beforeEach(async ({ page }) => {
            await preparePage(page);
        });

        test('shows seeded alerts, filters, runs scan, and resolves an alert', async ({
            page,
        }) => {
            await openAnomalyAlerts(page);
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');

            const duplicateRow = page
                .getByRole('row')
                .filter({ hasText: 'Duplicate supplier bill' });
            await expect(duplicateRow).toBeVisible();
            await expect(
                duplicateRow.getByText('Open', { exact: true }),
            ).toBeVisible();
            await expect(
                duplicateRow.getByText('High', { exact: true }),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Off-hours manual journal' })
                    .getByText('Acknowledged', { exact: true }),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Unit price spike' })
                    .getByText('Resolved', { exact: true }),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Split payment threshold' })
                    .getByText('Dismissed', { exact: true }),
            ).toBeVisible();

            await expect(
                page.getByTestId('anomaly-kpi-open-value'),
            ).toHaveText('1');
            await expect(
                page.getByTestId('anomaly-kpi-high-critical-value'),
            ).toHaveText('3');
            await expect(
                page.getByTestId('anomaly-kpi-acknowledged-value'),
            ).toHaveText('1');
            await expect(
                page.getByTestId('anomaly-kpi-resolved-value'),
            ).toHaveText('1');
            const numericStyle = await page
                .getByTestId('anomaly-kpi-open-value')
                .evaluate((element) => getComputedStyle(element).fontVariantNumeric);
            expect(numericStyle).toContain('tabular-nums');

            await selectFilter(
                page,
                0,
                'Resolved',
                'status',
                'resolved',
            );
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Unit price spike' }),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Duplicate supplier bill' }),
            ).toHaveCount(0);
            await resetFilters(page);

            await selectFilter(
                page,
                1,
                'Critical',
                'severity',
                'critical',
            );
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Split payment threshold' }),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Duplicate supplier bill' }),
            ).toHaveCount(0);
            await resetFilters(page);

            await selectFilter(
                page,
                2,
                'Unit price spike',
                'rule_code',
                'UNIT_PRICE_SPIKE',
            );
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Unit price spike' }),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Duplicate supplier bill' }),
            ).toHaveCount(0);
            await resetFilters(page);
            await expect(duplicateRow).toBeVisible();

            const resolvedDialog = await openRowDetail(
                page,
                'Unit price spike',
            );
            await expect(
                resolvedDialog.getByTestId('anomaly-detail-rule-code'),
            ).toHaveText('UNIT_PRICE_SPIKE');
            await expect(
                resolvedDialog.getByTestId('anomaly-resolve-submit'),
            ).toBeDisabled();
            await expect(
                resolvedDialog.getByText(
                    'This alert is already resolved or dismissed.',
                    { exact: true },
                ),
            ).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(resolvedDialog).toBeHidden();

            const dialog = await openRowDetail(page, 'Duplicate supplier bill');
            await expect(
                dialog.getByTestId('anomaly-detail-rule-code'),
            ).toHaveText('DUPLICATE_SUPPLIER_BILL');
            await expect(
                dialog.getByText('match_basis', { exact: true }),
            ).toBeVisible();

            const submit = dialog.getByTestId('anomaly-resolve-submit');
            await expect(submit).toBeDisabled();
            await dialog
                .getByTestId('anomaly-resolution-note')
                .fill(RESOLUTION_NOTE);
            await expect(submit).toBeEnabled();
            await dialog.getByTestId('anomaly-resolution-status').click();
            await page
                .getByRole('option', { name: 'Resolved', exact: true })
                .click();

            const resolveResponsePromise = page.waitForResponse(
                (response) =>
                    /^\/api\/anomaly-alerts\/[^/]+\/resolve$/.test(
                        new URL(response.url()).pathname,
                    ) && response.request().method() === 'POST',
            );
            await submit.click();
            const resolveResponse = await resolveResponsePromise;
            expect(resolveResponse.status()).toBe(200);
            const resolvedPayload = (await resolveResponse.json()) as {
                data: { ulid: string; status: string; resolution_note: string };
            };
            expect(resolvedPayload.data.status).toBe('resolved');
            expect(resolvedPayload.data.resolution_note).toBe(RESOLUTION_NOTE);
            await expect(dialog).toBeHidden();
            await expect(
                page
                    .locator('[data-sonner-toast]')
                    .filter({ hasText: 'Financial anomaly alert updated.' }),
            ).toBeVisible();

            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: 'Duplicate supplier bill' })
                    .getByText('Resolved', { exact: true }),
            ).toBeVisible();
            await expect(
                page.getByTestId('anomaly-kpi-open-value'),
            ).toHaveText('0');
            await expect(
                page.getByTestId('anomaly-kpi-resolved-value'),
            ).toHaveText('2');

            await page.getByTestId('anomaly-lookback').fill('7');
            const scanResponsePromise = page.waitForResponse(
                (response) =>
                    new URL(response.url()).pathname ===
                        '/api/anomaly-alerts/scan' &&
                    response.request().method() === 'POST',
            );
            await page.getByTestId('anomaly-scan-button').click();
            const scanResponse = await scanResponsePromise;
            expect(scanResponse.status()).toBe(200);
            const scanRequest = scanResponse.request().postDataJSON() as {
                lookback_days: number;
            };
            expect(scanRequest.lookback_days).toBe(7);
            const scanResult = (await scanResponse.json()) as {
                scanned_rules: number;
                created_count: number;
                open_count: number;
            };
            expect(scanResult.scanned_rules).toBe(4);
            await expect(
                page
                    .locator('[data-sonner-toast]')
                    .filter({
                        hasText: 'Scan completed for the last 7 days',
                    }),
            ).toBeVisible();
        });
    });
}

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`Anomaly Alerts mobile 390x844 (${scheme})`, () => {
        test.use({ viewport: MOBILE, colorScheme: scheme });

        test.beforeEach(async ({ page }) => {
            await preparePage(page);
        });

        test('shows seeded alert cards with KPI strip and zero horizontal overflow', async ({
            page,
        }) => {
            await openAnomalyAlerts(page);
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');
            await expect(page.getByTestId('mobile-card-list')).toBeVisible();

            for (const label of [
                'Duplicate supplier bill',
                'Off-hours manual journal',
                'Unit price spike',
                'Split payment threshold',
            ]) {
                await expect(
                    page
                        .getByTestId('mobile-card')
                        .filter({ hasText: label }),
                ).toBeVisible();
            }

            await expect(
                page.getByTestId('anomaly-kpi-high-critical-value'),
            ).toHaveText('3');
            await expect(page.getByTestId('filter-button')).toBeVisible();
            await expectNoHorizontalOverflow(page);
        });
    });
}

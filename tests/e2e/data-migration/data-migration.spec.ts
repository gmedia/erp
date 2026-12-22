import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';
import {
    RUN_ID,
    ULID_PATTERN,
    apiJson,
    contrastRatio,
    createCustomerBatch,
    createFinancialSet,
    createStagedBatch,
    csv,
    drainQueue,
    expectNoHorizontalOverflow,
    openingDate,
    pickBranches,
    textAndBackground,
    type StagedBatch,
} from './helpers';

/**
 * Guided Cutover & Migration Wizard (T7A-PR6, #1607). Data disiapkan spec sendiri lewat API chunk upload
 * dan API migrasi data (#845); tidak bergantung pada seeder demo opsional `DemoCutoverMigrationSeeder`,
 * karena perusahaan kedua mengubah Entity Switcher untuk spec lain. Hanya batch master yang benar-benar
 * di-commit lalu di-rollback (tanpa dampak buku besar); batch finansial berhenti di dry-run.
 */

const PAGE_URL = '/settings/data-migration';

function pathOf(url: string): string {
    return new URL(url).pathname;
}

async function openBatch(
    page: Page,
    ulid: string,
    step: string,
): Promise<void> {
    await page.goto(`${PAGE_URL}?batch=${ulid}&step=${step}`);
    await expect(page.getByTestId('cutover-wizard')).toBeVisible();
}

async function forceEnglishLocale(page: Page): Promise<void> {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'en');
    });
}

function reconcileResponse(page: Page) {
    return page.waitForResponse(
        (response) =>
            pathOf(response.url()) ===
                '/api/data-migration/reconcile-dry-run' &&
            response.request().method() === 'POST',
    );
}

test.describe('Guided cutover wizard (desktop)', () => {
    test.use({ viewport: { width: 1440, height: 900 }, colorScheme: 'light' });

    test.beforeEach(async ({ page }) => {
        await forceEnglishLocale(page);
        await login(page);
    });

    test('presets, chunked upload, mapping, and staging run through the UI with ULID URLs', async ({
        page,
    }) => {
        const [first] = await pickBranches(page);
        const date = await openingDate(page);

        await page.goto(PAGE_URL);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Data Migration' }),
        ).toBeVisible();
        await expect(page.getByTestId('cutover-batch-list')).toBeVisible();

        const presets = page.waitForResponse(
            (response) =>
                pathOf(response.url()) === '/api/data-migration/presets' &&
                response.status() === 200,
        );
        await page.getByTestId('new-batch').click();
        await presets;

        for (const source of ['accurate', 'jurnal', 'odoo', 'excel_standard']) {
            await expect(page.getByTestId(`source-${source}`)).toBeVisible();
        }

        await page.getByTestId('entity-select').click();
        await page
            .getByRole('option', { name: 'Customers', exact: true })
            .click();
        await page.getByTestId('source-accurate').click();
        const accurateHeaders = await page
            .getByTestId('template-headers')
            .innerText();
        await page.getByTestId('source-odoo').click();
        await expect
            .poll(() => page.getByTestId('template-headers').innerText())
            .not.toBe(accurateHeaders);

        await page.getByTestId('source-excel_standard').click();
        await page.getByTestId('entity-select').click();
        await page.getByRole('option', { name: 'GL opening balances' }).click();
        await expect(page.getByTestId('template-headers')).toContainText(
            'account_code',
        );

        const contents = csv(
            [
                'account_code',
                'account_name',
                'debit',
                'credit',
                'branch_code',
                'currency_code',
                'opening_date',
            ],
            [
                ['11110', 'Kas dan Bank', 90000000, 0, first.id, 'IDR', date],
                ['11200', 'Piutang Usaha', 35000000, 0, first.id, 'IDR', date],
                ['21100', 'Utang Usaha', 0, 25000000, first.id, 'IDR', date],
                [
                    '31000',
                    'Modal dan Saldo Laba',
                    0,
                    100000000,
                    first.id,
                    'IDR',
                    date,
                ],
            ],
        );

        await page.locator('#cutover-file').setInputFiles({
            name: `saldo-awal-${RUN_ID}.csv`,
            mimeType: 'text/csv',
            buffer: Buffer.from(contents),
        });
        await expect(page.getByTestId('create-batch')).toBeEnabled({
            timeout: 30000,
        });
        await page
            .locator('#cutover-name')
            .fill(`Saldo awal antarmuka ${RUN_ID}`);

        const created = page.waitForResponse(
            (response) =>
                pathOf(response.url()) === '/api/data-migration/batches' &&
                response.request().method() === 'POST',
        );
        await page.getByTestId('create-batch').click();
        expect((await created).status()).toBe(201);
        await expect(page).toHaveURL(
            new RegExp(`batch=${ULID_PATTERN.source}&step=mapping`, 'i'),
        );

        await expect(page.getByTestId('column-mapping-step')).toBeVisible();
        await expect(
            page.getByTestId('mapping-select-account_code'),
        ).toContainText('account_code');
        await expect(page.getByTestId('stage-batch')).toBeEnabled();

        const staged = page.waitForResponse(
            (response) =>
                /^\/api\/data-migration\/batches\/[^/]+\/stage$/.test(
                    pathOf(response.url()),
                ) && response.request().method() === 'POST',
        );
        await page.getByTestId('stage-batch').click();
        expect((await staged).status()).toBe(200);

        await expect(page.getByTestId('staging-review-step')).toBeVisible();
        await expect(page.getByTestId('staging-row-2')).toHaveAttribute(
            'data-status',
            'valid',
        );
        await expect(page.getByTestId('step-dry_run')).toBeEnabled();
        await expect(page.getByTestId('step-commit')).toBeDisabled();
    });

    test('downloads CSV and XLSX cutover templates from the upload step', async ({
        page,
    }) => {
        await page.goto(`${PAGE_URL}?new=1`);
        await expect(page.getByTestId('preset-upload-step')).toBeVisible();

        await page.getByTestId('entity-select').click();
        await page
            .getByRole('option', { name: 'Customers', exact: true })
            .click();

        const templateHeaders = page.getByTestId('template-headers');
        await expect(templateHeaders).toContainText('Kode Pelanggan');
        const headersText = await templateHeaders.innerText();

        for (const format of ['csv', 'xlsx'] as const) {
            const button = page.getByTestId(`download-template-${format}`);
            await expect(button).toBeEnabled();

            const downloadResponse = page.waitForResponse((response) => {
                const url = new URL(response.url());

                return (
                    url.pathname ===
                        '/api/data-migration/templates/accurate/customers' &&
                    url.searchParams.get('format') === format &&
                    response.request().method() === 'GET'
                );
            });

            await button.click();
            const response = await downloadResponse;

            expect(response.status()).toBe(200);
            expect(response.headers()['content-disposition']).toContain(
                `cutover-accurate-customers.${format}`,
            );
        }

        expect(await templateHeaders.innerText()).toBe(headersText);
    });

    test('sample row switch defaults off and applies to template and ZIP bundle downloads without changing template headers', async ({
        page,
    }) => {
        await page.goto(`${PAGE_URL}?new=1`);
        await expect(page.getByTestId('preset-upload-step')).toBeVisible();

        const sampleSwitch = page.getByTestId('include-sample-switch');
        await expect(sampleSwitch).toBeVisible();
        await expect(sampleSwitch).toHaveAttribute('aria-checked', 'false');
        await expect(
            page.getByTestId('download-template-bundle-csv'),
        ).toBeVisible();
        await expect(
            page.getByTestId('download-template-bundle-xlsx'),
        ).toBeVisible();

        const defaultBundle = page.waitForResponse((response) => {
            const url = new URL(response.url());

            return (
                url.pathname ===
                    '/api/data-migration/templates/accurate/bundle' &&
                url.searchParams.get('format') === 'csv' &&
                url.searchParams.get('sample') === '0' &&
                response.request().method() === 'GET'
            );
        });
        await page.getByTestId('download-template-bundle-csv').click();
        const defaultBundleResponse = await defaultBundle;
        expect(defaultBundleResponse.status()).toBe(200);
        expect(defaultBundleResponse.headers()['content-type']).toContain(
            'application/zip',
        );
        expect(
            defaultBundleResponse.headers()['content-disposition'],
        ).toContain('cutover-accurate-bundle-csv.zip');

        await page.getByTestId('entity-select').click();
        await page
            .getByRole('option', { name: 'Customers', exact: true })
            .click();

        const templateHeaders = page.getByTestId('template-headers');
        await expect(templateHeaders).toContainText('Kode Pelanggan');
        const headersText = await templateHeaders.innerText();

        const defaultTemplate = page.waitForResponse((response) => {
            const url = new URL(response.url());

            return (
                url.pathname ===
                    '/api/data-migration/templates/accurate/customers' &&
                url.searchParams.get('format') === 'csv' &&
                url.searchParams.get('sample') === '0' &&
                response.request().method() === 'GET'
            );
        });
        await page.getByTestId('download-template-csv').click();
        expect((await defaultTemplate).status()).toBe(200);

        await sampleSwitch.click();
        await expect(sampleSwitch).toHaveAttribute('aria-checked', 'true');

        const sampledTemplate = page.waitForResponse((response) => {
            const url = new URL(response.url());

            return (
                url.pathname ===
                    '/api/data-migration/templates/accurate/customers' &&
                url.searchParams.get('format') === 'xlsx' &&
                url.searchParams.get('sample') === '1' &&
                response.request().method() === 'GET'
            );
        });
        await page.getByTestId('download-template-xlsx').click();
        expect((await sampledTemplate).status()).toBe(200);

        for (const format of ['csv', 'xlsx'] as const) {
            const bundle = page.waitForResponse((response) => {
                const url = new URL(response.url());

                return (
                    url.pathname ===
                        '/api/data-migration/templates/accurate/bundle' &&
                    url.searchParams.get('format') === format &&
                    url.searchParams.get('sample') === '1' &&
                    response.request().method() === 'GET'
                );
            });

            await page
                .getByTestId(`download-template-bundle-${format}`)
                .click();
            const response = await bundle;

            expect(response.status()).toBe(200);
            expect(response.headers()['content-type']).toContain(
                'application/zip',
            );
            expect(response.headers()['content-disposition']).toContain(
                `cutover-accurate-bundle-${format}.zip`,
            );
        }

        expect(await templateHeaders.innerText()).toBe(headersText);
    });

    test('references panel loads scoped branches and warehouses on demand and supports copy feedback', async ({
        page,
    }) => {
        const [branch] = await pickBranches(page);
        const warehouses = await apiJson<
            Array<{
                id: number;
                ulid: string;
                code: string | null;
                name: string;
                branch_id: number | null;
            }>
        >(page, 'get', '/api/warehouses?per_page=50');
        expect(warehouses.length).toBeGreaterThan(0);
        const warehouse = warehouses[0];

        const referenceRequests: string[] = [];
        page.on('request', (request) => {
            if (pathOf(request.url()) === '/api/data-migration/references') {
                referenceRequests.push(request.url());
            }
        });

        await page.goto(`${PAGE_URL}?new=1`);
        await expect(page.getByTestId('preset-upload-step')).toBeVisible();
        await expect(
            page.getByTestId('cutover-references-toggle'),
        ).toBeVisible();
        await expect(page.getByTestId('cutover-references-panel')).toHaveCount(
            0,
        );
        expect(referenceRequests).toHaveLength(0);

        const references = page.waitForResponse(
            (response) =>
                pathOf(response.url()) === '/api/data-migration/references' &&
                response.request().method() === 'GET',
        );
        await page.getByTestId('cutover-references-toggle').click();
        expect((await references).status()).toBe(200);

        const panel = page.getByTestId('cutover-references-panel');
        await expect(panel).toBeVisible();
        await expect(panel).toContainText(branch.name);
        await expect(panel).toContainText(branch.ulid);
        await expect(panel).toContainText(warehouse.name);
        await expect(panel).toContainText(warehouse.code ?? 'Code not set');

        const surface = await panel.evaluate((element) => {
            const style = getComputedStyle(element);

            return {
                shadow: style.boxShadow,
                border: style.borderTopWidth,
            };
        });
        expect(surface).toEqual({ shadow: 'none', border: '0px' });

        await page
            .context()
            .grantPermissions(['clipboard-read', 'clipboard-write']);
        await panel.getByTestId(`copy-branch-ulid-${branch.id}`).click();
        await expect(
            page.getByText('Copied to the clipboard.').first(),
        ).toBeVisible();
        await expect
            .poll(() => page.evaluate(() => navigator.clipboard.readText()))
            .toBe(branch.ulid);

        if (warehouse.code) {
            await panel
                .getByTestId(`copy-warehouse-code-${warehouse.id}`)
                .click();
            await expect
                .poll(() => page.evaluate(() => navigator.clipboard.readText()))
                .toBe(warehouse.code);
        }

        await page.evaluate(() => {
            Object.defineProperty(navigator, 'clipboard', {
                configurable: true,
                value: undefined,
            });
        });
        await panel.getByTestId(`copy-branch-id-${branch.id}`).click();
        await expect(
            page.getByText('Could not copy to the clipboard.').first(),
        ).toBeVisible();
    });

    test('staging viewer lists row-level validation errors', async ({
        page,
    }) => {
        const [first] = await pickBranches(page);
        const batch = await createStagedBatch(page, {
            name: `Master pelanggan bermasalah ${RUN_ID}`,
            entity: 'customers',
            contents: csv(
                ['customer_code', 'name', 'email', 'branch_code'],
                [
                    [
                        `PLG-${RUN_ID}-v1`,
                        'PT Sinar Kencana Abadi',
                        `sinarkencana.${RUN_ID}@example.com`,
                        first.id,
                    ],
                    [
                        `PLG-${RUN_ID}-v2`,
                        '',
                        `tanpanama.${RUN_ID}@example.com`,
                        first.id,
                    ],
                ],
            ),
        });

        await openBatch(page, batch.ulid, 'staging');
        await expect(page.getByTestId('staging-review-step')).toBeVisible();

        await page.getByTestId('row-filter-invalid').click();
        await expect(page.getByTestId('staging-row-3')).toHaveAttribute(
            'data-status',
            'invalid',
        );
        await expect(page.getByTestId('row-errors-3')).toContainText('name');
        await expect(page.getByTestId('staging-row-2')).toHaveCount(0);
    });

    test('dry-run reconciles a balanced set: Dr = Cr and 39900 = 0.00 in every branch', async ({
        page,
    }) => {
        test.setTimeout(120000);
        const [first, second] = await pickBranches(page);
        const set = await createFinancialSet(page, `${RUN_ID}t`, {
            tied: true,
        });

        await openBatch(page, set.gl.ulid, 'dry_run');
        await expect(page.getByTestId('dry-run-scope')).toBeVisible();
        await page.getByTestId(`scope-${set.ar.ulid}`).click();
        await page.getByTestId(`scope-${set.ap.ulid}`).click();

        const reconcile = reconcileResponse(page);
        await page.getByTestId('run-dry-run').click();
        expect((await reconcile).status()).toBe(200);

        const report = page.getByTestId('dry-run-report');
        await expect(report).toHaveAttribute('data-commit-ready', 'true');
        await expect(page.getByTestId('journal-balance')).toContainText(
            'Balanced',
        );
        await expect(page.getByTestId('blocking-reasons')).toHaveCount(0);

        for (const branch of [first, second]) {
            const row = page.getByTestId(`branch-row-${branch.id}`);
            await expect(row).toHaveAttribute('data-balanced', 'true');
            await expect(row).toHaveAttribute('data-clearing-zero', 'true');
            await expect(
                page.getByTestId(`branch-clearing-${branch.id}`),
            ).toHaveAttribute('data-value', '0.00');

            const debit = await page
                .getByTestId(`branch-debit-${branch.id}`)
                .getAttribute('data-value');
            const credit = await page
                .getByTestId(`branch-credit-${branch.id}`)
                .getAttribute('data-value');
            expect(debit).toBe(credit);
        }

        const clearing = page.getByTestId(`branch-clearing-${first.id}`);
        await expect(clearing).toHaveCSS('text-align', 'right');
        expect(
            await clearing.evaluate(
                (element) => getComputedStyle(element).fontVariantNumeric,
            ),
        ).toContain('tabular-nums');

        const surface = await page
            .getByTestId('branch-reconciliation')
            .evaluate((element) => {
                const style = getComputedStyle(element);

                return {
                    shadow: style.boxShadow,
                    border: style.borderTopWidth,
                };
            });
        expect(surface).toEqual({ shadow: 'none', border: '0px' });

        await expect(
            page.getByTestId('cutover-wizard').getByTestId('batch-status'),
        ).toHaveAttribute('data-status', 'validated');
        await expect(page.getByTestId('continue-to-commit')).toBeVisible();
    });

    test('dry-run blocks commit when subledger and 39900 do not tie out', async ({
        page,
    }) => {
        test.setTimeout(120000);
        const set = await createFinancialSet(page, `${RUN_ID}b`, {
            tied: false,
        });

        await openBatch(page, set.gl.ulid, 'dry_run');
        await page.getByTestId(`scope-${set.ar.ulid}`).click();
        await page.getByTestId(`scope-${set.ap.ulid}`).click();

        const reconcile = reconcileResponse(page);
        await page.getByTestId('run-dry-run').click();
        expect((await reconcile).status()).toBe(200);

        await expect(page.getByTestId('dry-run-report')).toHaveAttribute(
            'data-commit-ready',
            'false',
        );
        await expect(page.getByTestId('blocking-reasons')).toBeVisible();
        await expect(
            page
                .locator(
                    '[data-testid^="branch-row-"][data-clearing-zero="false"]',
                )
                .first(),
        ).toBeVisible();
        await expect(page.getByTestId('continue-to-commit')).toHaveCount(0);
        await expect(page.getByTestId('step-commit')).toBeDisabled();
        await expect(
            page.getByTestId('cutover-wizard').getByTestId('batch-status'),
        ).toHaveAttribute('data-status', 'dry_run_failed');
    });

    test('commit step lists the reconciled set and keeps the batch untouched when the dialog is cancelled', async ({
        page,
    }) => {
        test.setTimeout(120000);
        const set = await createFinancialSet(page, `${RUN_ID}c`, {
            tied: true,
        });
        const ulids = [set.gl.ulid, set.ar.ulid, set.ap.ulid];

        await apiJson(page, 'post', '/api/data-migration/reconcile-dry-run', {
            batch_ulids: ulids,
        });
        await openBatch(page, set.gl.ulid, 'commit');

        await expect(page.getByTestId('commit-set').locator('li')).toHaveCount(
            3,
        );
        await page.getByTestId('commit-cutover').click();
        await expect(page.getByTestId('commit-dialog')).toBeVisible();
        await page
            .getByTestId('commit-dialog')
            .getByRole('button', { name: 'Cancel' })
            .click();
        await expect(page.getByTestId('commit-dialog')).toHaveCount(0);

        for (const ulid of ulids) {
            const batch = await apiJson<StagedBatch>(
                page,
                'get',
                `/api/data-migration/batches/${ulid}`,
            );
            expect(batch.status).toBe('validated');
        }
    });

    test('a master batch commits in the background and rolls back behind the confirmation guard', async ({
        page,
    }) => {
        test.setTimeout(180000);
        const batch = await createCustomerBatch(page, `${RUN_ID}m`);

        await openBatch(page, batch.ulid, 'dry_run');
        const dryRun = page.waitForResponse(
            (response) =>
                pathOf(response.url()) ===
                    `/api/data-migration/batches/${batch.ulid}/dry-run` &&
                response.request().method() === 'POST',
        );
        await page.getByTestId('run-dry-run').click();
        expect((await dryRun).status()).toBe(200);
        await expect(page.getByTestId('dry-run-report')).toHaveAttribute(
            'data-commit-ready',
            'true',
        );
        await page.getByTestId('continue-to-commit').click();

        await page.getByTestId('commit-cutover').click();
        const commit = page.waitForResponse(
            (response) =>
                pathOf(response.url()) ===
                    `/api/data-migration/batches/${batch.ulid}/commit` &&
                response.request().method() === 'POST',
        );
        await page.getByTestId('confirm-commit').click();
        expect([200, 202]).toContain((await commit).status());

        await page
            .getByTestId('commit-progress')
            .or(page.getByTestId('open-rollback'))
            .first()
            .waitFor({
                timeout: 30000,
            });

        if (await page.getByTestId('commit-progress').isVisible()) {
            drainQueue();
        }

        await expect(page.getByTestId('open-rollback')).toBeVisible({
            timeout: 60000,
        });
        await expect(
            page.getByTestId('cutover-wizard').getByTestId('batch-status'),
        ).toHaveAttribute('data-status', 'committed');

        await page.getByTestId('open-rollback').click();
        const dialog = page.getByTestId('rollback-dialog');
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText('Tier 1');
        await expect(dialog).toContainText('Tier 2');

        const confirm = page.getByTestId('confirm-rollback');
        await expect(confirm).toBeDisabled();
        await page.getByTestId('rollback-acknowledge').click();
        await expect(confirm).toBeEnabled();

        const rollback = page.waitForResponse(
            (response) =>
                pathOf(response.url()) ===
                    `/api/data-migration/batches/${batch.ulid}/rollback` &&
                response.request().method() === 'POST',
        );
        await confirm.click();
        expect((await rollback).status()).toBe(200);

        await expect(
            page
                .getByTestId('commit-step')
                .getByText('Cutover rolled back', { exact: true }),
        ).toBeVisible();
        const rolledBack = await apiJson<StagedBatch>(
            page,
            'get',
            `/api/data-migration/batches/${batch.ulid}`,
        );
        expect(rolledBack.status).toBe('rolled_back');
    });
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`Guided cutover wizard (mobile 390x844, ${scheme})`, () => {
        test.use({
            viewport: { width: 390, height: 844 },
            colorScheme: scheme,
        });

        test.beforeEach(async ({ page }) => {
            await forceEnglishLocale(page);
            await login(page);
        });

        test('every step fits without horizontal overflow and keeps flat, readable token surfaces', async ({
            page,
        }) => {
            test.setTimeout(180000);
            const [first] = await pickBranches(page);
            const set = await createFinancialSet(
                page,
                `${RUN_ID}${scheme[0]}`,
                { tied: true },
            );
            await apiJson(
                page,
                'post',
                '/api/data-migration/reconcile-dry-run',
                {
                    batch_ulids: [set.gl.ulid, set.ar.ulid, set.ap.ulid],
                },
            );

            await page.goto(PAGE_URL);
            await expect(page.getByTestId('batch-cards')).toBeVisible();
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');
            await expectNoHorizontalOverflow(page);

            await page.goto(`${PAGE_URL}?new=1`);
            await expect(page.getByTestId('preset-upload-step')).toBeVisible();
            await expect(
                page.getByTestId('include-sample-switch'),
            ).toBeVisible();
            await expect(
                page.getByTestId('download-template-bundle-csv'),
            ).toBeVisible();
            await expectNoHorizontalOverflow(page);

            for (const step of [
                'upload',
                'mapping',
                'staging',
                'dry_run',
                'commit',
            ]) {
                const box = await page
                    .getByTestId(`step-${step}`)
                    .boundingBox();
                expect(box, `step-${step} has a bounding box`).not.toBeNull();
                if (!box) continue;
                expect(
                    box.x + box.width,
                    `step-${step} fits inside the 390px viewport`,
                ).toBeLessThanOrEqual(390);
            }

            const references = page.waitForResponse(
                (response) =>
                    pathOf(response.url()) ===
                        '/api/data-migration/references' &&
                    response.request().method() === 'GET',
            );
            await page.getByTestId('cutover-references-toggle').click();
            expect((await references).status()).toBe(200);
            await expect(
                page.getByTestId('cutover-references-panel'),
            ).toBeVisible();
            await expect(
                page.getByTestId('cutover-references-panel'),
            ).toContainText(first.name);
            await expectNoHorizontalOverflow(page);

            await page.getByTestId('entity-select').click();
            await page
                .getByRole('option', { name: 'Customers', exact: true })
                .click();
            await expect(
                page.getByTestId('download-template-csv'),
            ).toBeVisible();
            await expect(
                page.getByTestId('download-template-xlsx'),
            ).toBeVisible();
            await expectNoHorizontalOverflow(page);

            const steps: Array<[string, string]> = [
                ['mapping', 'column-mapping-step'],
                ['staging', 'staging-review-step'],
                ['dry_run', 'dry-run-step'],
                ['commit', 'commit-step'],
            ];

            for (const [step, testId] of steps) {
                await openBatch(page, set.gl.ulid, step);
                await expect(page.getByTestId(testId)).toBeVisible();
                await expectNoHorizontalOverflow(page);
            }

            await openBatch(page, set.gl.ulid, 'dry_run');
            await expect(
                page.getByTestId(`branch-clearing-${first.id}`),
            ).toHaveAttribute('data-value', '0.00');

            const surface = await page
                .getByTestId('branch-reconciliation')
                .evaluate((element) => {
                    const style = getComputedStyle(element);

                    return {
                        shadow: style.boxShadow,
                        border: style.borderTopWidth,
                    };
                });
            expect(surface).toEqual({ shadow: 'none', border: '0px' });

            for (const testId of [
                `branch-debit-${first.id}`,
                `branch-clearing-${first.id}`,
            ]) {
                const { text, background } = await textAndBackground(
                    page,
                    testId,
                );

                expect(
                    contrastRatio(text, background),
                    `${testId} contrast in ${scheme}`,
                ).toBeGreaterThanOrEqual(4.5);
            }

            await expectNoHorizontalOverflow(page);
        });
    });
}

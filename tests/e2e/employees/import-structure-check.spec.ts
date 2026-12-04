import { expect, test, type Page, type Route } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import * as os from 'node:os';
import * as path from 'node:path';
import { login } from '../helpers';

const CHECK_ROUTE = '**/api/employees/import/structure-check';
const IMPORT_ROUTE = '**/api/employees/import';
const EVIDENCE_DIR =
    process.env.E716B_EVIDENCE_DIR ??
    path.join(os.homedir(), '.erp-agent', 'e716b-evidence');

const csv = [
    'employee_id,name,email,department,position,branch,hire_date,employment_status',
    'EMP-001,John Doe,john@example.com,IT,Developer,Head Office,2023-01-01,regular',
    'EMP-002,Jane Doe,jane@example.com,IT,Developer,Head Office,2023-02-01,regular',
].join('\n');

const validReport = {
    available: true,
    engine: 'php',
    supported: true,
    ok: true,
    format: 'csv',
    encoding: 'utf-8',
    delimiter: ',',
    header: {
        expected: [
            'employee_id',
            'name',
            'email',
            'department',
            'position',
            'branch',
            'hire_date',
            'employment_status',
        ],
        found: [
            'employee_id',
            'name',
            'email',
            'department',
            'position',
            'branch',
            'hire_date',
            'employment_status',
        ],
        missing: [],
        unexpected: [],
        order_matches: true,
    },
    rows: { data_rows: 2, max_columns: 8, columns_consistent: true },
    issues: [],
    limits: {
        max_bytes: 10485760,
        max_rows: 50000,
        max_columns: 64,
        max_issues: 200,
        truncated: false,
        issues_truncated: false,
    },
    duration_ms: 4,
};

const warningReport = {
    ...validReport,
    ok: false,
    header: {
        ...validReport.header,
        found: [
            'employee_id',
            'name',
            'department',
            'position',
            'branch',
            'hire_date',
            'employment_status',
            'notes',
        ],
        missing: ['email'],
        unexpected: ['notes'],
        order_matches: false,
    },
    rows: { data_rows: 2, max_columns: 8, columns_consistent: false },
    issues: [
        {
            severity: 'error',
            code: 'missing_required_column',
            message: 'Required column [email] is missing.',
            row: 1,
            column: 'email',
        },
        {
            severity: 'warning',
            code: 'unexpected_column',
            message: 'Unexpected column [notes] is ignored by the importer.',
            row: 1,
            column: 'notes',
        },
        {
            severity: 'error',
            code: 'ragged_row',
            message: 'Row has 7 columns but the header has 8.',
            row: 3,
        },
    ],
};

async function fulfillJson(route: Route, body: unknown, status = 200) {
    await route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify(body),
    });
}

const MOCK_UPLOAD_ID = '01JMOCKUPLOADIMPORT0000001';

async function mockChunkUpload(page: Page) {
    await page.route('**/api/uploads', (route) =>
        fulfillJson(
            route,
            {
                data: {
                    upload_id: MOCK_UPLOAD_ID,
                    total_chunks: 1,
                    received_indexes: [],
                },
            },
            201,
        ),
    );
    await page.route(`**/api/uploads/${MOCK_UPLOAD_ID}/chunks/0`, (route) =>
        fulfillJson(route, { data: { received_indexes: [0] } }),
    );
    await page.route(`**/api/uploads/${MOCK_UPLOAD_ID}/complete`, (route) =>
        fulfillJson(route, {
            data: {
                upload_id: MOCK_UPLOAD_ID,
                file_name: 'employees.csv',
                file_size: Buffer.byteLength(csv),
                mime_type: 'text/csv',
            },
        }),
    );
}

async function openEmployeesImport(page: Page) {
    const listResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/employees') &&
            response.request().method() === 'GET',
    );
    await page.goto('/employees');
    await listResponse.catch(() => undefined);

    const trigger = page
        .getByRole('button', { name: /^(import|impor)$/i })
        .first();
    await expect(trigger).toBeVisible({ timeout: 15000 });
    await trigger.click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

async function selectCsv(page: Page) {
    await mockChunkUpload(page);
    const dialog = page.getByRole('dialog');
    const uploaded = page.waitForResponse((response) =>
        response.url().includes(`/api/uploads/${MOCK_UPLOAD_ID}/complete`),
    );
    await dialog.locator('input[type="file"]').setInputFiles({
        name: 'employees.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(csv),
    });
    await uploaded;
    return dialog;
}

async function runStructureCheck(page: Page) {
    const dialog = page.getByRole('dialog');
    const checkButton = dialog.getByTestId('import-structure-check-button');
    await expect(checkButton).toBeEnabled();
    await checkButton.click();
    return dialog;
}

test.describe('Employee import structure check', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('shows an advisory ok result for a valid file', async ({ page }) => {
        await page.route(CHECK_ROUTE, (route) =>
            fulfillJson(route, validReport),
        );

        await openEmployeesImport(page);
        await selectCsv(page);
        const dialog = await runStructureCheck(page);

        const result = dialog.getByTestId('import-structure-check-result');
        await expect(result).toBeVisible();
        await expect(result).toHaveAttribute('data-status', 'ok');
        await expect(dialog.getByText('Structure looks good')).toBeVisible();
        await expect(
            dialog.getByText(
                'No structural problems were found in 2 data rows.',
            ),
        ).toBeVisible();

        await expect(
            dialog.getByRole('button', { name: /^(import|impor)$/i }),
        ).toBeEnabled();
    });

    test('shows warnings but still allows the import', async ({ page }) => {
        await page.route(CHECK_ROUTE, (route) =>
            fulfillJson(route, warningReport),
        );

        let importRequested = false;
        let importUploadId: string | undefined;
        await page.route(IMPORT_ROUTE, async (route) => {
            importRequested = true;
            importUploadId = route.request().postDataJSON()?.upload_id;
            await fulfillJson(route, {
                imported: 0,
                skipped: 0,
                errors: [],
            });
        });

        await openEmployeesImport(page);
        await selectCsv(page);
        const dialog = await runStructureCheck(page);

        const result = dialog.getByTestId('import-structure-check-result');
        await expect(result).toBeVisible();
        await expect(result).toHaveAttribute('data-status', 'warnings');
        await expect(dialog.getByText('3 issues found')).toBeVisible();
        await expect(dialog.getByText('Missing columns')).toBeVisible();
        await expect(dialog.getByText('Unexpected columns')).toBeVisible();
        await expect(
            dialog.getByText(
                'Row has a different number of columns than the header.',
            ),
        ).toBeVisible();

        const importButton = dialog.getByRole('button', {
            name: /^(import|impor)$/i,
        });
        await expect(importButton).toBeEnabled();
        await importButton.click();

        await expect.poll(() => importRequested).toBe(true);
        expect(importUploadId).toBe(MOCK_UPLOAD_ID);
        await expect(page.getByText('Import Completed')).toBeVisible({
            timeout: 10000,
        });
    });

    test('shows a clear message when the check is throttled', async ({
        page,
    }) => {
        await page.route(CHECK_ROUTE, (route) =>
            fulfillJson(route, { message: 'Too Many Attempts.' }, 429),
        );

        await openEmployeesImport(page);
        await selectCsv(page);
        const dialog = await runStructureCheck(page);

        await expect(
            dialog.getByTestId('import-structure-check-error'),
        ).toBeVisible();
        await expect(
            dialog.getByText(/Too many checks\. Wait a moment/),
        ).toBeVisible();
        await expect(
            dialog.getByRole('button', { name: /^(import|impor)$/i }),
        ).toBeEnabled();
    });

    test('shows a validation message for a 422 response', async ({ page }) => {
        await page.route(CHECK_ROUTE, (route) =>
            fulfillJson(
                route,
                {
                    message: 'The file field is required.',
                    errors: { file: ['The file field is required.'] },
                },
                422,
            ),
        );

        await openEmployeesImport(page);
        await selectCsv(page);
        const dialog = await runStructureCheck(page);

        await expect(
            dialog.getByTestId('import-structure-check-error'),
        ).toBeVisible();
        await expect(
            dialog.getByText(
                'The file could not be checked: The file field is required.',
            ),
        ).toBeVisible();
        await expect(
            dialog.getByRole('button', { name: /^(import|impor)$/i }),
        ).toBeEnabled();
    });

    test('shows a network message when the check cannot be reached', async ({
        page,
    }) => {
        await page.route(CHECK_ROUTE, (route) => route.abort('failed'));

        await openEmployeesImport(page);
        await selectCsv(page);
        const dialog = await runStructureCheck(page);

        await expect(
            dialog.getByTestId('import-structure-check-error'),
        ).toBeVisible();
        await expect(
            dialog.getByText(/Could not reach the structure check service/),
        ).toBeVisible();
        await expect(
            dialog.getByRole('button', { name: /^(import|impor)$/i }),
        ).toBeEnabled();
    });

    test('keeps check and import actions tappable at 360px', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 360, height: 800 });
        await page.route(CHECK_ROUTE, (route) =>
            fulfillJson(route, warningReport),
        );

        const dialog = await openEmployeesImport(page);
        await selectCsv(page);
        await runStructureCheck(page);

        await expect(dialog.getByText(/3 issues found/)).toBeVisible();

        const checkBox = await dialog
            .getByTestId('import-structure-check-button')
            .boundingBox();
        expect(checkBox?.height ?? 0).toBeGreaterThanOrEqual(44);

        await dialog.evaluate((element) => {
            const candidates = [
                element,
                ...Array.from(element.querySelectorAll('*')),
            ];
            const scroller = candidates.find((candidate) => {
                const style = window.getComputedStyle(candidate);
                return (
                    (style.overflowY === 'auto' ||
                        style.overflowY === 'scroll') &&
                    candidate.scrollHeight > candidate.clientHeight + 1
                );
            }) as HTMLElement | undefined;
            const target = scroller ?? (element as HTMLElement);
            target.scrollTop = target.scrollHeight;
        });

        const importButton = dialog.getByRole('button', {
            name: /^(import|impor)$/i,
        });
        await expect(importButton).toBeVisible();
        const importBox = await importButton.boundingBox();
        expect(importBox?.height ?? 0).toBeGreaterThanOrEqual(44);

        const horizontalOverflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth >
                document.documentElement.clientWidth + 1,
        );
        expect(horizontalOverflow).toBe(false);
    });

    test('captures mobile evidence at 360 light and 390 dark', async ({
        page,
    }) => {
        test.skip(
            !process.env.E716B_CAPTURE_EVIDENCE,
            'Set E716B_CAPTURE_EVIDENCE=1 to capture screenshots.',
        );

        mkdirSync(EVIDENCE_DIR, { recursive: true });

        await page.route(CHECK_ROUTE, (route) =>
            fulfillJson(route, warningReport),
        );
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );

        for (const capture of [
            {
                name: 'import-structure-check-360-light',
                width: 360,
                height: 800,
                theme: 'light',
            },
            {
                name: 'import-structure-check-390-dark',
                width: 390,
                height: 844,
                theme: 'dark',
            },
        ] as const) {
            await page.setViewportSize({
                width: capture.width,
                height: capture.height,
            });
            await page.emulateMedia({ colorScheme: capture.theme });
            await page.addInitScript(
                (appearance) => localStorage.setItem('appearance', appearance),
                capture.theme,
            );

            const dialog = await openEmployeesImport(page);
            await selectCsv(page);
            await runStructureCheck(page);

            const result = dialog.getByTestId('import-structure-check-result');
            await expect(result).toBeVisible();
            await expect(dialog.getByText(/3 masalah ditemukan/)).toBeVisible();

            const documentOverflow = await page.evaluate(
                () => document.documentElement.scrollWidth > window.innerWidth,
            );
            expect(documentOverflow).toBe(false);

            const panelOverflow = await result.evaluate(
                (element) => element.scrollWidth > element.clientWidth + 1,
            );
            expect(panelOverflow).toBe(false);

            const dialogOverflow = await dialog.evaluate(
                (element) => element.scrollWidth > element.clientWidth + 1,
            );
            expect(dialogOverflow).toBe(false);

            const buttonBox = await dialog
                .getByTestId('import-structure-check-button')
                .boundingBox();
            expect(buttonBox?.height ?? 0).toBeGreaterThanOrEqual(44);

            await result.screenshot({
                path: path.join(EVIDENCE_DIR, `${capture.name}.png`),
            });

            await page
                .getByRole('button', { name: /^(tutup|close)$/i })
                .first()
                .click();
        }
    });
});

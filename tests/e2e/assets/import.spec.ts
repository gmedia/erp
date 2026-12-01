import { expect, test } from '@playwright/test';
import * as fs from 'node:fs';
import * as path from 'node:path';
import { expectImportDialogWithoutStructureCheck, login } from '../helpers';

test.describe('Asset Import E2E Tests', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('can import assets via CSV', async ({ page }) => {
        // 1. Prepare CSV file
        const timestamp = Date.now();
        const uniqueAssetCode = `AST-${timestamp.toString().slice(-7)}`;

        const rowData = [
            uniqueAssetCode, // asset_code
            `E2E Asset ${timestamp}`, // name
            'Peralatan TI', // asset_category
            '', // asset_model
            'Kantor Pusat', // branch
            '', // location
            '', // department
            '', // employee
            '', // supplier
            '', // serial_number
            '', // barcode
            '2024-01-01', // purchase_date
            '15000000', // purchase_cost
            'IDR', // currency
            '', // warranty_end_date
            'active', // status
            'good', // condition
            'E2E Import Verification', // notes
        ];

        const header = [
            'asset_code,name,asset_category,asset_model,branch,location,department,employee,supplier',
            'serial_number,barcode,purchase_date,purchase_cost,currency,warranty_end_date,status,condition,notes',
        ].join(',');
        const csvContent = `${header}\n${rowData.join(',')}`;

        const fileName = `import_asset_${timestamp}.csv`;
        const filePath = path.join('/tmp', fileName);
        fs.writeFileSync(filePath, csvContent);

        // 2. Navigate to Assets page
        const listResponse = page.waitForResponse(
            (r) => r.url().includes('/api/assets') && r.status() === 200,
        );
        await page.goto('/assets');
        await listResponse;

        // 3. Open Import Dialog
        const importButton = page.getByRole('button', { name: /import/i });
        await expect(importButton).toBeVisible();
        await importButton.click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await expect(dialog.getByText('Import Data')).toBeVisible();

        // 4. Upload File
        const fileInput = dialog.locator('input[type="file"]');
        await fileInput.setInputFiles(filePath);

        // 5. Submit Import
        const submitButton = dialog.getByRole('button', { name: 'Import' });
        await submitButton.click();

        // 6. Verify Success
        try {
            await expect(page.getByText('Import Completed')).toBeVisible({
                timeout: 10000,
            });
            await expect(
                page.getByText('Successfully imported 1 rows.'),
            ).toBeVisible();
        } catch {
            // Check if error toast appeared instead
            await page.getByText('Import Failed').isVisible();
        }

        // Close dialog manually if it's still open
        if (await dialog.isVisible()) {
            await dialog.getByRole('button', { name: 'Close' }).first().click();
        }

        // 7. Verify Data in List
        // Search for the new asset
        const searchInput = page.getByPlaceholder('Search assets...');
        await expect(searchInput).toBeVisible({ timeout: 15000 });
        const searchResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/assets') &&
                r.request().method() === 'GET' &&
                r.url().includes('search='),
            { timeout: 15000 },
        );
        await searchInput.fill(uniqueAssetCode);
        await searchInput.press('Enter');
        await searchResponse;

        await expect(page.getByText(uniqueAssetCode)).toBeVisible();
        await expect(page.getByText(`E2E Asset ${timestamp}`)).toBeVisible();

        // Cleanup
        if (fs.existsSync(filePath)) {
            fs.unlinkSync(filePath);
        }
    });

    test('does not render the employee structure check action', async ({
        page,
    }) => {
        await expectImportDialogWithoutStructureCheck(
            page,
            '/assets',
            async () => {
                await expect(
                    page.getByPlaceholder('Search assets...'),
                ).toBeVisible({ timeout: 15000 });
            },
        );
    });

    test('shows error summary for invalid import', async ({ page }) => {
        // 1. Prepare Invalid CSV (missing asset_code)
        const rowData = [
            '', // asset_code
            'Invalid Asset', // name
            'Peralatan TI', // asset_category
            '', // asset_model
            'Kantor Pusat', // branch
            '', // location
            '', // department
            '', // employee
            '', // supplier
            '', // serial_number
            '', // barcode
            '2024-01-01', // purchase_date
            '15000000', // purchase_cost
            'IDR', // currency
            '', // warranty_end_date
            'active', // status
            'good', // condition
            'E2E Import Error Check', // notes
        ];

        const header = [
            'asset_code,name,asset_category,asset_model,branch,location,department,employee,supplier',
            'serial_number,barcode,purchase_date,purchase_cost,currency,warranty_end_date,status,condition,notes',
        ].join(',');
        const csvContent = `${header}\n${rowData.join(',')}`;

        const fileName = `invalid_import_${Date.now()}.csv`;
        const filePath = path.join('/tmp', fileName);
        fs.writeFileSync(filePath, csvContent);

        // 2. Open Import Dialog
        await page.goto('/assets');
        await expect(page.getByPlaceholder('Search assets...')).toBeVisible({
            timeout: 15000,
        });
        const importButton = page.getByRole('button', { name: /import/i });
        await importButton.click();

        // 3. Upload File
        const dialog = page.getByRole('dialog');
        const fileInput = dialog.locator('input[type="file"]');
        await fileInput.setInputFiles(filePath);

        // 4. Submit
        const submitButton = dialog.getByRole('button', { name: 'Import' });
        await submitButton.click();

        // 5. Verify Error Summary
        await expect(
            page.getByText('Import Finished with Errors'),
        ).toBeVisible();
        await expect(page.getByText('Errors: 1')).toBeVisible();

        // Check table content
        const errorTable = dialog.locator('table');
        await expect(errorTable).toBeVisible();
        await expect(errorTable).toContainText('Validation');

        // Cleanup
        if (fs.existsSync(filePath)) {
            fs.unlinkSync(filePath);
        }
    });
});

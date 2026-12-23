import { expect, test, type Page } from '@playwright/test';
import {
    accountId,
    firstId,
    getFiscalYearId,
    sendJson,
} from '../business-flows/helpers';
import {
    APPLY_FILTERS_LABEL,
    expectResponseOk,
    login,
    selectAsyncOption,
} from '../helpers';
import { openApOutstandingReport } from './helpers';

const REPORT_API = '/api/reports/ap-outstanding';
const EXPENSE_ACCOUNT_CODE = '51000';

interface NamedRecord {
    id: number;
    name: string;
}

function isoDate(offsetDays = 0): string {
    return new Date(Date.now() + offsetDays * 24 * 60 * 60 * 1000)
        .toISOString()
        .slice(0, 10);
}

async function createRecord(
    page: Page,
    path: string,
    body: { name: string } & Record<string, unknown>,
): Promise<NamedRecord> {
    const created = await sendJson(page, 'POST', path, body);
    expect(created.status, JSON.stringify(created.json)).toBe(201);

    return {
        id: Number((created.json.data as { id: number }).id),
        name: body.name,
    };
}

/**
 * Tiga tagihan terbuka milik test ini sendiri. Hanya `target` yang cocok dengan
 * pemasok DAN cabang terpilih; dua lainnya masing-masing meleset di satu filter,
 * jadi filter yang diabaikan API langsung menambah baris tabel.
 */
async function createBills(page: Page) {
    const suffix =
        `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();

    const branch = await createRecord(page, '/api/branches', {
        name: `Cabang Bandung ${suffix}`,
    });
    const otherBranch = await createRecord(page, '/api/branches', {
        name: `Cabang Semarang ${suffix}`,
    });

    const categoryId = await firstId(
        page,
        '/api/supplier-categories?per_page=1',
    );
    const supplier = await createRecord(page, '/api/suppliers', {
        name: `PT Sumber Makmur ${suffix}`,
        branch_id: branch.id,
        category_id: categoryId,
        status: 'active',
    });
    const otherSupplier = await createRecord(page, '/api/suppliers', {
        name: `CV Karya Abadi ${suffix}`,
        branch_id: branch.id,
        category_id: categoryId,
        status: 'active',
    });

    const fiscalYearId = await getFiscalYearId(page);
    const expenseAccountId = await accountId(page, EXPENSE_ACCOUNT_CODE);

    const createBill = async (
        supplierId: number,
        branchId: number,
    ): Promise<string> => {
        const created = await sendJson(page, 'POST', '/api/supplier-bills', {
            supplier_id: supplierId,
            branch_id: branchId,
            fiscal_year_id: fiscalYearId,
            bill_date: isoDate(),
            due_date: isoDate(30),
            currency: 'IDR',
            status: 'confirmed',
            items: [
                {
                    account_id: expenseAccountId,
                    description: 'Jasa pengiriman barang',
                    quantity: 1,
                    unit_price: 1500000,
                    discount_percent: 0,
                    tax_percent: 0,
                },
            ],
        });
        expect(created.status, JSON.stringify(created.json)).toBe(201);
        const bill = created.json.data as {
            bill_number: string;
            status: string;
        };
        expect(bill.status).toBe('confirmed');

        return bill.bill_number;
    };

    return {
        supplier,
        branch,
        target: await createBill(supplier.id, branch.id),
        sameSupplierOnly: await createBill(supplier.id, otherBranch.id),
        sameBranchOnly: await createBill(otherSupplier.id, branch.id),
    };
}

test.describe('AP Outstanding Report filters (#1938)', () => {
    test('filters the table by supplier and branch picked from the dropdowns', async ({
        page,
    }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        const bills = await createBills(page);
        await openApOutstandingReport(page);

        await page.getByRole('button', { name: /filters/i }).click();
        const dialog = page.getByRole('dialog', { name: 'Filters' });
        await expect(dialog).toBeVisible();

        const supplierSelect = dialog.getByRole('combobox', {
            name: 'Supplier',
            exact: true,
        });
        await selectAsyncOption(page, supplierSelect, bills.supplier.name);
        await expect(supplierSelect).toContainText(bills.supplier.name);

        const branchSelect = dialog.getByRole('combobox', {
            name: 'Branch',
            exact: true,
        });
        await selectAsyncOption(page, branchSelect, bills.branch.name);
        await expect(branchSelect).toContainText(bills.branch.name);

        const filteredResponse = page.waitForResponse((response) => {
            const url = new URL(response.url());

            return (
                response.request().method() === 'GET' &&
                url.pathname === REPORT_API &&
                url.searchParams.get('supplier_id') ===
                    String(bills.supplier.id) &&
                url.searchParams.get('branch_id') === String(bills.branch.id)
            );
        });
        await dialog
            .getByRole('button', { name: APPLY_FILTERS_LABEL.en })
            .click();
        await expectResponseOk(await filteredResponse);
        await expect(dialog).toBeHidden();

        const rows = page.locator('tbody tr');
        await expect(rows).toHaveCount(1);
        await expect(rows).toContainText(bills.target);
        await expect(rows).toContainText(bills.supplier.name);
        await expect(page.getByText(bills.sameSupplierOnly)).toHaveCount(0);
        await expect(page.getByText(bills.sameBranchOnly)).toHaveCount(0);
    });
});

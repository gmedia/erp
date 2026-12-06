import { expect, Page, test } from '@playwright/test';
import { apiGet, sendJson } from '../business-flows/helpers';
import { pickLeafAccounts } from '../fixtures/accounting';
import { login } from '../helpers';

/**
 * Master pajak (T1A-PR7, #969). Setiap test membuat datanya sendiri lewat API dan tidak
 * bergantung pada urutan atau data test lain. Seluruh URL resource memakai `ulid`.
 */

function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

async function loginIndonesian(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function createTaxGroup(
    page: Page,
): Promise<{ id: number; code: string }> {
    const suffix = uniqueSuffix();
    const code = `G-${suffix}`;
    const { status, json } = await sendJson(page, 'POST', '/api/tax-groups', {
        code,
        name: `Grup Uji ${suffix}`,
        tax_category: 'vat',
        description: null,
        is_active: true,
    });
    expect(status, 'create tax group').toBe(201);

    return { id: (json.data as { id: number }).id, code };
}

async function createTaxRule(
    page: Page,
    groupId: number,
): Promise<{ ulid: string; code: string }> {
    const [account] = await pickLeafAccounts(page, {
        type: 'liability',
        count: 1,
    });
    const suffix = uniqueSuffix();
    const code = `R-${suffix}`;
    const { status, json } = await sendJson(page, 'POST', '/api/tax-rules', {
        tax_group_id: groupId,
        code,
        name: `Aturan Uji ${suffix}`,
        tax_type: 'ppn_output',
        tax_object_code: null,
        rate_percent: '11.0000',
        dpp_basis_type: 'full_price',
        dpp_multiplier: '1.00000000',
        calculation_formula: null,
        is_inclusive: false,
        is_withholding: false,
        is_creditable: true,
        account_id: account.id,
        effective_from: '2026-01-01',
        effective_to: null,
        is_active: true,
    });
    expect(status, 'create tax rule').toBe(201);

    return { ulid: (json.data as { ulid: string }).ulid, code };
}

test.describe('Master pajak: aturan pajak & persetujuan U6', () => {
    test('aturan baru tampil dengan status Belum Disetujui U6', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const group = await createTaxGroup(page);
        const rule = await createTaxRule(page, group.id);

        await page.goto('/tax-rules');
        await page.getByPlaceholder('Cari aturan pajak...').fill(rule.code);

        const row = page.locator('tr', { hasText: rule.code }).first();
        await expect(row).toBeVisible();
        await expect(row.getByText('Belum Disetujui U6')).toBeVisible();
    });

    test('persetujuan U6 mengisi jejak konsultan dan memakai ulid di URL', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const group = await createTaxGroup(page);
        const rule = await createTaxRule(page, group.id);

        const approve = await sendJson(
            page,
            'POST',
            `/api/tax-rules/${rule.ulid}/approve-u6`,
            {
                consultant_approved_by_name: 'Konsultan Uji',
                consultant_license_ref: 'LIC-UJI-001',
                u6_verification_notes: 'Diverifikasi E2E',
            },
        );
        expect(approve.status).toBe(200);

        const fresh = await apiGet<{
            data: { consultant_approved_at: string | null };
        }>(page, `/api/tax-rules/${rule.ulid}`);
        expect(fresh.data.consultant_approved_at).not.toBeNull();
    });

    test('aturan dikenali lewat ulid 26 karakter', async ({ page }) => {
        await loginIndonesian(page);
        const group = await createTaxGroup(page);
        const rule = await createTaxRule(page, group.id);

        expect(rule.ulid).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/i);

        const byUlid = await apiGet<{ data: { code: string } }>(
            page,
            `/api/tax-rules/${rule.ulid}`,
        );
        expect(byUlid.data.code).toBe(rule.code);
    });
});

test.describe('Master pajak: grup pajak', () => {
    test('grup pajak yang dibuat muncul di tab Grup Pajak', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const group = await createTaxGroup(page);

        await page.goto('/tax-rules');
        await page.getByRole('tab', { name: 'Grup Pajak' }).click();
        await page.getByPlaceholder('Cari grup pajak...').fill(group.code);

        await expect(
            page.locator('tr', { hasText: group.code }).first(),
        ).toBeVisible();
    });
});

test.describe('Identitas pajak customer & cabang', () => {
    test('customer menyimpan NPWP, NITKU, dan status PKP lalu mengembalikannya', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const suffix = uniqueSuffix();
        const branch = await apiGet<{ data: { id: number }[] }>(
            page,
            '/api/branches?per_page=1',
        );
        const category = await apiGet<{ data: { id: number }[] }>(
            page,
            '/api/customer-categories?per_page=1',
        );

        const created = await sendJson(page, 'POST', '/api/customers', {
            name: `Pelanggan Uji ${suffix}`,
            email: `pelanggan-${suffix.toLowerCase()}@example.com`,
            phone: '081234567890',
            address: 'Jl. Uji 1',
            branch_id: branch.data[0].id,
            category_id: category.data[0].id,
            status: 'active',
            npwp_16: '0123456789012345',
            nitku_22: '0123456789012345678901',
            is_pkp: true,
        });
        expect(created.status).toBe(201);
        const customerId = (created.json.data as { id: number }).id;

        const shown = await apiGet<{
            data: { npwp_16: string; nitku_22: string; is_pkp: boolean };
        }>(page, `/api/customers/${customerId}`);
        expect(shown.data.npwp_16).toBe('0123456789012345');
        expect(shown.data.nitku_22).toBe('0123456789012345678901');
        expect(shown.data.is_pkp).toBe(true);
    });

    test('cabang menyimpan identitas pajak dan mengembalikannya', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const suffix = uniqueSuffix();

        const created = await sendJson(page, 'POST', '/api/branches', {
            name: `Cabang Uji ${suffix}`,
            npwp_16: '5555666677778888',
            nitku_22: '5555666677778888999900',
            is_pkp: true,
            tax_office_code: '040100',
            tax_address: 'Jl. Cabang 5',
        });
        expect(created.status).toBe(201);
        const branchId = (created.json.data as { id: number }).id;

        const shown = await apiGet<{
            data: { npwp_16: string; tax_office_code: string };
        }>(page, `/api/branches/${branchId}`);
        expect(shown.data.npwp_16).toBe('5555666677778888');
        expect(shown.data.tax_office_code).toBe('040100');
    });
});

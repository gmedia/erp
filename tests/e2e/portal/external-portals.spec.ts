import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { resolveArtisanRunner } from '../php-runner';

/**
 * T5B-PR12 (#1304): portal eksternal pelanggan dan vendor.
 *
 * Data akun berasal dari `DemoExternalPortalAndBankH2hSeeder`. Spesifikasi ini membaca
 * kode perusahaan, email akun, dan kata sandi awal lewat artisan/tinker agar tidak
 * menuliskan kredensial atau kode perusahaan di dalam test.
 */

interface PortalFixtures {
    companyCode: string;
    password: string;
    customer: { email: string; name: string };
    vendor: { email: string; name: string };
    inactiveCustomer: { email: string };
}

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
}

function portalFixtures(): PortalFixtures {
    const output = runTinker(
        [
            '$company = \\App\\Models\\Company::query()->orderByDesc("is_default")->orderBy("id")->first();',
            '$customer = \\App\\Models\\PortalAccount::query()->where("company_id", $company->id)->where("portal_type", "customer")->where("is_active", true)->first();',
            '$vendor = \\App\\Models\\PortalAccount::query()->where("company_id", $company->id)->where("portal_type", "supplier")->where("is_active", true)->first();',
            '$inactive = \\App\\Models\\PortalAccount::query()->where("company_id", $company->id)->where("portal_type", "customer")->where("is_active", false)->first();',
            'echo json_encode(["companyCode" => $company->code, "password" => \\Database\\Seeders\\DemoExternalPortalAndBankH2hSeeder::PORTAL_PASSWORD, "customer" => ["email" => $customer->email, "name" => $customer->name], "vendor" => ["email" => $vendor->email, "name" => $vendor->name], "inactiveCustomer" => ["email" => $inactive->email]]);',
        ].join(' '),
    );

    const line = output
        .trim()
        .split(/\r?\n/)
        .filter((value) => value.trim() !== '')
        .pop();

    if (!line) {
        throw new Error('Tinker tidak mengembalikan data akun portal.');
    }

    return JSON.parse(line) as PortalFixtures;
}

async function openLogin(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await page.goto('/portal/login');
    await page.waitForLoadState('networkidle');
}

async function submitLogin(
    page: Page,
    fixtures: PortalFixtures,
    email: string,
    password: string,
): Promise<void> {
    await page.fill('#portal-company-code', fixtures.companyCode);
    await page.fill('#portal-email', email);
    await page.fill('#portal-password', password);
    await page.getByTestId('portal-login-submit').click();
}

test.describe('Portal eksternal', () => {
    test('pelanggan dapat masuk dan melihat ruang kerja pelanggan', async ({
        page,
    }) => {
        const fixtures = portalFixtures();

        await openLogin(page);
        await submitLogin(
            page,
            fixtures,
            fixtures.customer.email,
            fixtures.password,
        );

        await page.waitForURL('**/portal/customer');
        await expect(page.getByTestId('portal-logout')).toBeVisible();
        await expect(page.getByRole('heading', { level: 1 })).toContainText(
            fixtures.customer.name,
        );
        await expect(
            page.getByRole('tab', { name: 'Faktur', exact: true }),
        ).toBeVisible();
    });

    test('pemasok dapat masuk dan melihat ruang kerja vendor', async ({
        page,
    }) => {
        const fixtures = portalFixtures();

        await openLogin(page);
        await submitLogin(
            page,
            fixtures,
            fixtures.vendor.email,
            fixtures.password,
        );

        await page.waitForURL('**/portal/vendor');
        await expect(
            page.getByRole('heading', { name: 'Ruang Kerja Vendor' }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Pesanan Pembelian', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Tagihan Vendor', exact: true }),
        ).toBeVisible();
    });

    test('akun portal nonaktif ditolak dengan pesan yang jelas', async ({
        page,
    }) => {
        const fixtures = portalFixtures();

        await openLogin(page);
        await submitLogin(
            page,
            fixtures,
            fixtures.inactiveCustomer.email,
            fixtures.password,
        );

        await expect(page.getByTestId('portal-login-error')).toBeVisible();
        await expect(page.getByTestId('portal-login-error')).toContainText(
            'tidak aktif',
        );
        await expect(page).toHaveURL(/\/portal\/login$/);
    });

    test('kredensial salah tidak membuka ruang kerja', async ({ page }) => {
        const fixtures = portalFixtures();

        await openLogin(page);
        await submitLogin(
            page,
            fixtures,
            fixtures.customer.email,
            'kata-sandi-tidak-cocok',
        );

        await expect(page.getByTestId('portal-login-error')).toBeVisible();
        await expect(page).toHaveURL(/\/portal\/login$/);
    });
});

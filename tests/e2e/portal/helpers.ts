import { expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

import { resolveArtisanRunner } from '../php-runner';

export interface PortalFixtures {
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

export function portalFixtures(): PortalFixtures {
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
        throw new Error('Tinker did not return portal account fixtures.');
    }

    return JSON.parse(line) as PortalFixtures;
}

export async function openPortalLogin(
    page: Page,
    locale: 'en' | 'id' = 'id',
): Promise<void> {
    await page.addInitScript(
        (value) => localStorage.setItem('app_locale', value),
        locale,
    );
    await page.goto('/portal/login');
    await expect(page.locator('#portal-company-code')).toBeVisible();
}

export async function submitPortalLogin(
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

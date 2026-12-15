import { expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

import { authHeaders } from '../business-flows/helpers';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

export type ApiMarketplaceConnection = {
    id: number;
    ulid: string;
    name: string;
    provider: string;
};

export function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toLowerCase();
}

export async function loginWithLocale(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, DEFAULT_E2E_EMAIL, 'password', {
        requireDashboard: false,
    });
}

export async function createConnectionViaApi(
    page: Page,
    data: Record<string, unknown>,
): Promise<ApiMarketplaceConnection> {
    const headers = await authHeaders(page);
    const response = await page.request.post('/api/marketplace/connections', {
        headers,
        data,
    });
    const body = await response.text();
    expect(response.status(), body).toBe(201);

    return (JSON.parse(body) as { data: ApiMarketplaceConnection }).data;
}

export async function deleteConnectionViaApi(
    page: Page,
    ulid: string,
): Promise<void> {
    try {
        const headers = await authHeaders(page);
        await page.request.delete(`/api/marketplace/connections/${ulid}`, {
            headers,
        });
    } catch {
        // Cleanup best-effort: test may have already signed out or deleted it.
    }
}

export async function openConnectionsPage(page: Page): Promise<void> {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.url().includes('/api/marketplace/connections') &&
            response.request().method() === 'GET',
    );
    await page.goto('/marketplace/connections');
    const response = await responsePromise;
    expect(response.status()).toBeLessThan(400);
    await expect(
        page.getByRole('heading', { name: 'Koneksi Marketplace' }),
    ).toBeVisible();
}

export function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
}

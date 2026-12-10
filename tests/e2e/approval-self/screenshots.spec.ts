import { expect, test, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';
import {
    createSelfApprovalFixture,
    destroySelfApprovalFixture,
    type SelfApprovalFixture,
} from './support/fixture';

/**
 * Bukti visual #858 (bukan bagian suite CI). Mengambil PNG ke SHOTS_DIR
 * (default ~/.erp-agent/shots-858). Setiap viewport memakai fixture sendiri
 * agar tidak saling memengaruhi (permintaan yang sudah disetujui tidak lagi
 * tampil di tab Menunggu).
 *
 *   SHOTS_DIR=... bash scripts/e2e-full.sh tests/e2e/approval-self/screenshots.spec.ts
 */

const SHOTS_DIR =
    process.env.SHOTS_DIR ?? `${process.env.HOME}/.erp-agent/shots-858`;

let fixture: SelfApprovalFixture;

function uniqueToken(label: string): string {
    return `${label}${Date.now()}${Math.floor(Math.random() * 100000)}`;
}

async function approveAndShot(
    page: Page,
    width: number,
    label: string,
): Promise<void> {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/my-approvals');

    const card = page
        .locator('div')
        .filter({ hasText: fixture.assetName })
        .filter({
            has: page.getByRole('button', { name: 'Setujui', exact: true }),
        })
        .last();
    await expect(card).toBeVisible({ timeout: 15000 });
    await page.screenshot({
        path: `${SHOTS_DIR}/persetujuan-saya-${label}-sebelum.png`,
        fullPage: true,
    });

    await card.getByRole('button', { name: 'Setujui', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await page.screenshot({
        path: `${SHOTS_DIR}/persetujuan-saya-${label}-dialog.png`,
    });

    const decision = page.waitForResponse(
        (r) =>
            r
                .url()
                .includes(
                    `/api/my-approvals/${fixture.approvalRequestUlid}/approve`,
                ) && r.request().method() === 'POST',
    );
    await dialog
        .getByRole('button', { name: 'Konfirmasi Persetujuan', exact: true })
        .click();
    await decision;
    await expect(dialog).toBeHidden();

    await page.getByRole('tab', { name: /^Disetujui/ }).click();
    await expect(page.getByText(fixture.assetName)).toBeVisible({
        timeout: 15000,
    });
    await page.screenshot({
        path: `${SHOTS_DIR}/persetujuan-saya-${label}-setelah.png`,
        fullPage: true,
    });
}

test.describe('Bukti visual self-approval (#858)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        fixture = createSelfApprovalFixture(
            DEFAULT_E2E_EMAIL,
            uniqueToken('shot'),
        );
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
        mkdirSync(SHOTS_DIR, { recursive: true });
    });

    test.afterEach(() => {
        if (fixture) {
            destroySelfApprovalFixture(fixture);
        }
    });

    test('Persetujuan Saya di ponsel 390', async ({ page }) => {
        await approveAndShot(page, 390, 'ponsel-390');
    });

    test('Persetujuan Saya di desktop 1280', async ({ page }) => {
        await approveAndShot(page, 1280, 'desktop-1280');
    });

    test('Tab Persetujuan aset dengan tanda self-approval di ponsel 390 dan desktop 1280', async ({
        page,
        request,
    }) => {
        const token = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        const approve = await request.post(
            `/api/my-approvals/${fixture.approvalRequestId}/approve`,
            {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${token}`,
                },
                data: { comments: 'bukti visual' },
            },
        );
        expect(approve.ok()).toBeTruthy();

        for (const [label, width] of [
            ['ponsel-390', 390],
            ['desktop-1280', 1280],
        ] as const) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto(`/assets/${fixture.assetUlid}`);
            if (width < 640) {
                await page.getByTestId('asset-profile-tab-select').click();
                await page
                    .getByTestId('asset-profile-tab-option-approvals')
                    .click();
            } else {
                await page.getByRole('tab', { name: /^Persetujuan/ }).click();
            }
            await expect(
                page.getByText('(menyetujui sendiri)', { exact: true }),
            ).toBeVisible();
            await page.screenshot({
                path: `${SHOTS_DIR}/riwayat-persetujuan-${label}-self-approval.png`,
                fullPage: true,
            });
        }
    });
});

import { expect, test, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';
import {
    createSelfApprovalFixture,
    destroySelfApprovalFixture,
    type SelfApprovalFixture,
} from './support/fixture';

/**
 * Bukti visual #862 (i18n kartu Riwayat Persetujuan), bukan bagian suite CI.
 * Mengambil PNG ke SHOTS_DIR (default ~/.erp-agent/shots/e862).
 *
 *   SHOTS_DIR=... bash scripts/e2e-full.sh tests/e2e/approval-self/approval-history-shots.spec.ts
 */

const SHOTS_DIR =
    process.env.SHOTS_DIR ?? `${process.env.HOME}/.erp-agent/shots/e862`;

const CASES = [
    { locale: 'id', width: 1280, height: 800 },
    { locale: 'id', width: 390, height: 844 },
    { locale: 'en', width: 1280, height: 800 },
    { locale: 'en', width: 390, height: 844 },
] as const;

const TAB_NAME: Record<'id' | 'en', string> = {
    id: 'Persetujuan',
    en: 'Approvals',
};

const SELF_LABEL: Record<'id' | 'en', string> = {
    id: '(menyetujui sendiri)',
    en: '(self-approval)',
};

let fixture: SelfApprovalFixture;

function uniqueToken(label: string): string {
    return `${label}${Date.now()}${Math.floor(Math.random() * 100000)}`;
}

async function openApprovalsTab(
    page: Page,
    locale: 'id' | 'en',
    width: number,
): Promise<void> {
    const approvals = page.waitForResponse(
        (r) =>
            r
                .url()
                .includes(
                    `/api/entity-states/asset/${fixture.assetUlid}/approvals`,
                ) && r.request().method() === 'GET',
    );

    if (width < 640) {
        await page.getByTestId('asset-profile-tab-select').click();
        await page.getByTestId('asset-profile-tab-option-approvals').click();
    } else {
        await page
            .getByRole('tab', { name: TAB_NAME[locale], exact: true })
            .click();
    }

    const response = await approvals;
    expect(response.ok()).toBeTruthy();
}

test.describe('Bukti visual Riwayat Persetujuan (#862)', () => {
    test.beforeEach(async ({ page, request }) => {
        fixture = createSelfApprovalFixture(
            DEFAULT_E2E_EMAIL,
            uniqueToken('e862'),
        );
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });

        const token = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        const approve = await request.post(
            `/api/my-approvals/${fixture.approvalRequestUlid}/approve`,
            {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${token}`,
                },
                data: { comments: 'bukti visual e862' },
            },
        );
        expect(approve.ok()).toBeTruthy();

        mkdirSync(SHOTS_DIR, { recursive: true });
    });

    test.afterEach(() => {
        if (fixture) {
            destroySelfApprovalFixture(fixture);
        }
    });

    for (const { locale, width, height } of CASES) {
        test(`kartu Riwayat Persetujuan locale ${locale} lebar ${width}`, async ({
            page,
        }) => {
            await page.addInitScript(
                (value: string) => localStorage.setItem('app_locale', value),
                locale,
            );
            await page.setViewportSize({ width, height });
            await page.goto(`/assets/${fixture.assetUlid}`);

            await openApprovalsTab(page, locale, width);

            await expect(
                page.getByText(SELF_LABEL[locale], { exact: true }),
            ).toBeVisible();

            await page.screenshot({
                path: `${SHOTS_DIR}/approval-history-${locale}-${width}.png`,
                fullPage: true,
            });
        });
    }
});

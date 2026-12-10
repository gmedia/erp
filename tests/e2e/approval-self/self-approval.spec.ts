import {
    expect,
    test,
    type APIRequestContext,
    type Page,
} from '@playwright/test';
import { DEFAULT_E2E_EMAIL, expectResponseOk, login } from '../helpers';
import {
    createSelfApprovalFixture,
    destroySelfApprovalFixture,
    type SelfApprovalFixture,
} from './support/fixture';

/**
 * #858: pengaju yang juga approver boleh menyetujui permintaannya sendiri,
 * dan riwayat menandai persetujuan itu sebagai self-approval.
 *
 * Mandiri: setiap test membuat fixture sendiri (flow, aset, permintaan) dengan
 * token unik, dan menghapus hanya datanya di afterEach. Tidak memakai
 * pipeline atau flow demo, dan tidak bergantung pada urutan test.
 */

let fixture: SelfApprovalFixture;

function uniqueToken(): string {
    return `${Date.now()}${Math.floor(Math.random() * 100000)}`;
}

async function readApiToken(page: Page): Promise<string> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) throw new Error('api_token missing from browser localStorage');
    return token;
}

async function approveViaApi(
    request: APIRequestContext,
    token: string,
    approvalRequestUlid: string,
): Promise<void> {
    const response = await request.post(
        `/api/my-approvals/${approvalRequestUlid}/approve`,
        {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${token}`,
            },
            data: { comments: 'E2E self-approval' },
        },
    );
    expect(
        response.ok(),
        `approve API gagal: ${response.status()}`,
    ).toBeTruthy();
}

test.describe('Self-approval (#858)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        fixture = createSelfApprovalFixture(DEFAULT_E2E_EMAIL, uniqueToken());
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
    });

    test.afterEach(() => {
        if (fixture) {
            destroySelfApprovalFixture(fixture);
        }
    });

    test('pengaju yang juga approver dapat menyetujui permintaannya dari Persetujuan Saya', async ({
        page,
    }) => {
        await page.goto('/my-approvals');

        const card = page
            .locator('div')
            .filter({ hasText: fixture.assetName })
            .filter({
                has: page.getByRole('button', { name: 'Setujui', exact: true }),
            })
            .last();
        await expect(card).toBeVisible({ timeout: 15000 });

        await card
            .getByRole('button', { name: 'Setujui', exact: true })
            .click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();

        const decision = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/my-approvals/${fixture.approvalRequestUlid}/approve`,
                    ) && r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', {
                name: 'Konfirmasi Persetujuan',
                exact: true,
            })
            .click();
        await expectResponseOk(await decision);

        await expect(dialog).toBeHidden();
    });

    test('API riwayat menandai persetujuan pengaju sendiri sebagai is_self_approval', async ({
        page,
        request,
    }) => {
        const token = await readApiToken(page);
        await approveViaApi(request, token, fixture.approvalRequestUlid);

        const response = await request.get(
            `/api/entity-states/asset/${fixture.assetUlid}/approvals`,
            {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${token}`,
                },
            },
        );
        expect(
            response.ok(),
            `riwayat API gagal: ${response.status()}`,
        ).toBeTruthy();

        const body = (await response.json()) as {
            data: Array<{
                id: number;
                steps: Array<{
                    acted_by: number | null;
                    is_self_approval: boolean;
                }>;
            }>;
        };

        const approval = body.data.find(
            (r) => r.id === fixture.approvalRequestId,
        );
        expect(
            approval,
            'permintaan fixture harus ada di riwayat',
        ).toBeDefined();

        const actedStep = approval!.steps.find((s) => s.acted_by !== null);
        expect(
            actedStep,
            'langkah yang disetujui harus punya acted_by',
        ).toBeDefined();
        expect(actedStep!.is_self_approval).toBe(true);
    });

    test('tab Persetujuan di aset menampilkan tanda self-approval', async ({
        page,
        request,
    }) => {
        const token = await readApiToken(page);
        await approveViaApi(request, token, fixture.approvalRequestUlid);

        await page.goto(`/assets/${fixture.assetUlid}`);

        const approvalsTab = page.getByRole('tab', {
            name: 'Persetujuan',
            exact: true,
        });
        const approvals = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/entity-states/asset/${fixture.assetUlid}/approvals`,
                    ) && r.request().method() === 'GET',
        );
        await approvalsTab.click();
        await expectResponseOk(await approvals);

        const panel = page.getByRole('tabpanel', {
            name: 'Persetujuan',
            exact: true,
        });
        await expect(
            panel.getByText('Riwayat Persetujuan', { exact: true }),
        ).toBeVisible();
        await expect(
            panel.getByText('(menyetujui sendiri)', { exact: true }),
        ).toBeVisible();
    });
});

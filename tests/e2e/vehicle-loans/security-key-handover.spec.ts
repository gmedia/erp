import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { DEFAULT_E2E_EMAIL, expectResponseOk, login } from '../helpers';
import {
    VEHICLE_LOAN_SECURITY_PATH,
    apiRequest,
    seedApprovedLoan,
    uploadPhotoToken,
} from './helpers';

const enLang = JSON.parse(
    readFileSync(resolve(process.cwd(), 'lang/en.json'), 'utf8'),
) as {
    common: Record<string, string>;
    vehicle_loan_toast: Record<string, string>;
    vehicle_loan_page: Record<string, Record<string, string>>;
};
const commonText = enLang.common;
const toastText = enLang.vehicle_loan_toast;
const pageText = enLang.vehicle_loan_page;

const MIN_TOUCH_TARGET = 44;

const PNG = {
    name: 'selfie.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        'base64',
    ),
};

interface ReadyLoan {
    ulid: string;
    code: string;
    requesterName: string;
}

interface SecurityQueueItem {
    id: number;
    ulid: string;
    code: string;
    requester_name: string;
}

async function seedReadyLoan(page: Page): Promise<ReadyLoan> {
    const loanUlid = await seedApprovedLoan(page);

    const selfieUploadId = await uploadPhotoToken(
        page,
        'vehicle_loan_selfie',
        PNG,
    );
    const pickup = await apiRequest(
        page,
        'post',
        `/api/vehicle-loans/${loanUlid}/pickups`,
        {
            multipart: {
                photo_mode: 'with_driver',
                selfie_upload_id: selfieUploadId,
            },
        },
    );
    expect(pickup.ok()).toBeTruthy();

    const queue = await apiRequest(
        page,
        'get',
        '/api/vehicle-loans/security-queue',
    );
    expect(queue.ok()).toBeTruthy();
    const payload = (await queue.json()) as {
        data?: SecurityQueueItem[];
    };
    const found = payload.data?.find((item) => item.ulid === loanUlid);
    if (!found) {
        throw new Error(`Seeded loan ${loanUlid} is missing from security queue`);
    }

    return {
        ulid: loanUlid,
        code: found.code,
        requesterName: found.requester_name,
    };
}

async function openSecurityQueue(page: Page): Promise<void> {
    const queue = page.waitForResponse(
        (response) =>
            response.url().includes('/api/vehicle-loans/security-queue') &&
            response.request().method() === 'GET',
    );
    await page.goto(VEHICLE_LOAN_SECURITY_PATH);
    await expectResponseOk(await queue);
    await expect(
        page.getByRole('heading', { name: pageText.security.title }),
    ).toBeVisible();
}

async function filterByCode(page: Page, code: string): Promise<void> {
    await page.locator('#security-search').fill(code);
    await expect(page.getByText(code, { exact: true })).toBeVisible();
}

async function openHandoverDialog(page: Page, code: string) {
    const card = page
        .locator('[data-slot="card"]')
        .filter({ hasText: code })
        .first();
    const trigger = card.getByRole('button', {
        name: pageText.security.handover_button,
    });
    await expect(trigger).toBeVisible();
    const triggerBox = await trigger.boundingBox();
    await trigger.click();

    const dialog = page.getByRole('alertdialog');
    await expect(dialog).toBeVisible();

    return { dialog, trigger, triggerBox };
}

async function captureDialogScreenshot(
    page: Page,
    name: string,
): Promise<void> {
    if (process.env.E2E_CAPTURE !== '1') return;

    const dir = process.env.E2E_SCREENSHOT_DIR ?? '/tmp/opencode/v738';
    await page.screenshot({
        path: `${dir}/${name}.png`,
        fullPage: true,
    });
}

test.describe('Vehicle Loans key handover confirmation', () => {
    test.use({ locale: 'en-US' });

    test.beforeEach(async ({ page }) => {
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
    });

    test('cancel closes the confirmation without sending the handover', async ({
        page,
    }) => {
        const loan = await seedReadyLoan(page);
        await openSecurityQueue(page);
        await filterByCode(page, loan.code);

        let handoverPosts = 0;
        page.on('request', (request) => {
            if (
                request.method() === 'POST' &&
                request.url().includes('/handover')
            ) {
                handoverPosts += 1;
            }
        });

        const { dialog, trigger } = await openHandoverDialog(page, loan.code);
        await expect(
            dialog.getByText(loan.code, { exact: true }),
        ).toBeVisible();
        await expect(dialog.getByText(loan.requesterName)).toBeVisible();

        await dialog.getByRole('button', { name: commonText.cancel }).click();
        await expect(dialog).not.toBeVisible();

        await page.waitForTimeout(400);
        expect(handoverPosts).toBe(0);
        await expect(trigger).toBeVisible();
    });

    test('confirm sends exactly one handover and shows the success toast', async ({
        page,
    }) => {
        const loan = await seedReadyLoan(page);
        await openSecurityQueue(page);
        await filterByCode(page, loan.code);

        const { dialog } = await openHandoverDialog(page, loan.code);

        const handoverResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/handover') &&
                response.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: commonText.confirm }).click();
        await expectResponseOk(await handoverResponse);

        await expect(
            page.getByText(toastText.security_key_handed_over),
        ).toBeVisible();
        await expect(dialog).not.toBeVisible();
        await expect(
            page.getByText(pageText.security.key_handed_badge).first(),
        ).toBeVisible();
    });

    test('rapid repeated confirm taps send only one handover request', async ({
        page,
    }) => {
        const loan = await seedReadyLoan(page);
        await openSecurityQueue(page);
        await filterByCode(page, loan.code);

        let handoverCalls = 0;
        await page.route(
            '**/api/vehicle-loans/pickups/*/handover',
            async (route) => {
                handoverCalls += 1;
                await new Promise((done) => setTimeout(done, 700));
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'ok' }),
                });
            },
        );

        const { dialog } = await openHandoverDialog(page, loan.code);
        const confirm = dialog.getByRole('button', {
            name: commonText.confirm,
        });
        await confirm.evaluate((button) => {
            button.click();
            button.click();
        });

        await expect(
            dialog.getByRole('button', { name: commonText.saving }),
        ).toBeDisabled();

        await page.waitForTimeout(1500);
        expect(handoverCalls).toBe(1);
        await expect(
            page.getByText(toastText.security_key_handed_over),
        ).toBeVisible();
        await expect(dialog).not.toBeVisible();
    });

    test('failed handover keeps the dialog open and a retry succeeds', async ({
        page,
    }) => {
        const loan = await seedReadyLoan(page);
        await openSecurityQueue(page);
        await filterByCode(page, loan.code);

        let handoverCalls = 0;
        await page.route(
            '**/api/vehicle-loans/pickups/*/handover',
            async (route) => {
                handoverCalls += 1;
                if (handoverCalls === 1) {
                    await route.fulfill({
                        status: 500,
                        contentType: 'application/json',
                        body: JSON.stringify({ message: 'server error' }),
                    });

                    return;
                }

                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'ok' }),
                });
            },
        );

        const { dialog } = await openHandoverDialog(page, loan.code);
        await dialog.getByRole('button', { name: commonText.confirm }).click();

        await expect(
            page.getByText(toastText.security_handover_failed),
        ).toBeVisible();
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('button', { name: commonText.confirm }),
        ).toBeEnabled();

        await dialog.getByRole('button', { name: commonText.confirm }).click();

        await expect(
            page.getByText(toastText.security_key_handed_over),
        ).toBeVisible();
        await expect(dialog).not.toBeVisible();
        expect(handoverCalls).toBe(2);
    });

    for (const width of [360, 390]) {
        test(`${width}px: confirmation is readable and touch targets meet 44px`, async ({
            page,
        }) => {
            const loan = await seedReadyLoan(page);
            await page.setViewportSize({ width, height: 844 });
            await openSecurityQueue(page);
            await filterByCode(page, loan.code);

            const { dialog, triggerBox } = await openHandoverDialog(
                page,
                loan.code,
            );

            expect(triggerBox).not.toBeNull();
            if (triggerBox) {
                expect(triggerBox.height).toBeGreaterThanOrEqual(
                    MIN_TOUCH_TARGET,
                );
            }

            await expect(
                dialog.getByText(loan.code, { exact: true }),
            ).toBeVisible();
            await expect(dialog.getByText(loan.requesterName)).toBeVisible();

            const overflow = await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            );
            expect(overflow).toBeLessThanOrEqual(1);

            for (const name of [commonText.cancel, commonText.confirm]) {
                const button = dialog.getByRole('button', { name });
                await expect(button).toBeVisible();
                await expect
                    .poll(async () => (await button.boundingBox())?.height ?? 0)
                    .toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
            }

            await captureDialogScreenshot(page, `security-handover-${width}px`);

            await dialog
                .getByRole('button', { name: commonText.cancel })
                .click();
            await expect(dialog).not.toBeVisible();
        });
    }
});

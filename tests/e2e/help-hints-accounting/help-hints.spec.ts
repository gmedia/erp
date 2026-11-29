import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

async function openAccountDialog(page: Page) {
    await login(page, undefined, undefined, { requireDashboard: false });
    await page.goto('/accounts');
    await page.waitForLoadState('networkidle');

    const addButton = page.getByRole('button', { name: /New Root Account/i });
    await expect(addButton).toBeVisible({ timeout: 15000 });
    await addButton.click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

/**
 * The tooltip is portaled, so the dialog is a sibling. Assert the point at the
 * tooltip centre actually hit-tests to the tooltip instead of the dialog.
 */
async function expectTooltipPaintedAboveDialog(page: Page, testId: string) {
    const tooltip = page.getByTestId(testId);
    await expect(tooltip).toBeVisible();

    await expect
        .poll(async () => {
            const box = await tooltip.boundingBox();
            if (!box) {
                return false;
            }

            return page.evaluate(
                ({ x, y, id }) => {
                    const element = document.elementFromPoint(x, y);
                    return Boolean(element?.closest(`[data-testid="${id}"]`));
                },
                {
                    x: box.x + box.width / 2,
                    y: box.y + box.height / 2,
                    id: testId,
                },
            );
        })
        .toBe(true);
}

test.describe('Contextual help hints (#663)', () => {
    test('desktop hover shows the explanation for account type', async ({
        page,
    }) => {
        const dialog = await openAccountDialog(page);
        const hint = dialog.getByTestId('help-hint-account.type');
        await expect(hint).toBeVisible();

        await hint.hover();

        await expect(
            page.getByTestId('help-hint-tooltip-account.type'),
        ).toContainText(/asset, liability, equity/i);
        await expectTooltipPaintedAboveDialog(
            page,
            'help-hint-tooltip-account.type',
        );
        await expect(
            page.getByTestId('help-hint-popover-account.type'),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-radix-popper-content-wrapper]'),
        ).toHaveCount(1);
    });

    test('keyboard focus and Enter opens the normal balance explanation', async ({
        page,
    }) => {
        const dialog = await openAccountDialog(page);
        const hint = dialog.getByTestId('help-hint-account.normal_balance');
        await expect(hint).toBeVisible();

        await hint.focus();
        await page.keyboard.press('Enter');

        await expect(
            page.getByTestId('help-hint-popover-account.normal_balance'),
        ).toBeVisible();
        await expect(
            page.getByTestId('help-hint-tooltip-account.normal_balance'),
        ).toHaveCount(0);
    });
});

test.describe('Contextual help hints on mobile (#663)', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 844 } });

    test('mobile 390 tap opens only the cash flow popover', async ({
        page,
    }) => {
        const dialog = await openAccountDialog(page);
        const hint = dialog.getByTestId('help-hint-account.cash_flow');
        await expect(hint).toBeVisible();

        await hint.tap();

        await expect(
            page.getByTestId('help-hint-popover-account.cash_flow'),
        ).toBeVisible();
        // Touch devices must not render the hover tooltip at all.
        await expect(
            page.getByTestId('help-hint-tooltip-account.cash_flow'),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-radix-popper-content-wrapper]'),
        ).toHaveCount(1);
    });
});

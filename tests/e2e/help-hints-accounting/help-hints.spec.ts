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
        ).toBeVisible();
        await expect(
            page.getByTestId('help-hint-tooltip-account.type'),
        ).toContainText(/asset, liability, equity/i);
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
    });
});

test.describe('Contextual help hints on mobile (#663)', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 844 } });

    test('mobile 390 tap opens the cash flow explanation', async ({ page }) => {
        const dialog = await openAccountDialog(page);
        const hint = dialog.getByTestId('help-hint-account.cash_flow');
        await expect(hint).toBeVisible();

        await hint.tap();

        await expect(
            page.getByTestId('help-hint-popover-account.cash_flow'),
        ).toBeVisible();
    });
});

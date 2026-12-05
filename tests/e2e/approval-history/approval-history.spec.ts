import { test, expect } from '@playwright/test';
import { createAsset, deleteAsset, searchAsset } from '../assets/helpers';
import { expectResponseOk } from '../helpers';

test.describe('Approval History', () => {
  test('displays approval history tab on asset profile', async ({ page }) => {
    const timestamp = Date.now();
    const assetName = `Asset For Approval ${timestamp}`;

    await createAsset(page, { name: assetName });

    await page.goto('/assets');
    await searchAsset(page, assetName);
    
    // Find the asset row and click View
    const row = page.locator('tr', { hasText: assetName }).first();
    await expect(row).toBeVisible();
    
    const actionsCell = row.locator('td').last();
    // Click the actions menu button
    const menuBtn = actionsCell.locator('button[aria-haspopup="menu"], button[role="button"]').first();
    await menuBtn.click();
    
    const viewItem = page.getByRole('menuitem', { name: /View/i });
    await viewItem.click();

    await expect(page).toHaveURL(/\/assets\/\w+/);

    await page.evaluate(() => localStorage.setItem('app_locale', 'id'));
    await page.reload();

    // Click on Approvals tab
    const approvalsTab = page.getByRole('tab', { name: /Persetujuan/i });

    const approvalsResponse = page.waitForResponse(
        r => r.url().includes('/api/entity-states/asset/') && r.url().includes('/approvals') && r.request().method() === 'GET'
    );
    await approvalsTab.click();
    await expectResponseOk(await approvalsResponse);

    // Verify the tab panel is visible
    const tabContent = page.getByRole('tabpanel', { name: /Persetujuan/i });
    await expect(tabContent).toBeVisible();

    await expect(
      tabContent.getByText('Riwayat Persetujuan', { exact: true })
    ).toBeVisible();

    // Cleanup: helper aset masih mengandalkan label English (placeholder & menu "Delete"),
    // jadi kembalikan locale ke en sebelum menghapus.
    await page.evaluate(() => localStorage.setItem('app_locale', 'en'));
    await page.goto('/assets');
    await deleteAsset(page, assetName);
  });
});

import { test, expect } from '@playwright/test';
import { createAsset, deleteAsset, searchAsset } from '../assets/helpers';
import { expectResponseOk } from '../helpers';

test.describe('Approval History', () => {
  test('displays approval history tab on asset profile', async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    const timestamp = Date.now();
    const assetName = `Asset For Approval ${timestamp}`;

    // Create an asset
    await createAsset(page, { name: assetName });

    // Navigate to the asset profile
    await page.goto('/assets');
    await searchAsset(page, assetName);
    
    // Find the asset row and click View
    const row = page.locator('tr', { hasText: assetName }).first();
    await expect(row).toBeVisible();
    
    const actionsCell = row.locator('td').last();
    // Click the actions menu button
    const menuBtn = actionsCell.locator('button[aria-haspopup="menu"], button[role="button"]').first();
    await menuBtn.click();
    
    // Click View
    const viewItem = page.getByRole('menuitem', { name: /Lihat/i });
    await viewItem.click();

    // Verify we are on the profile page
    await expect(page).toHaveURL(/\/assets\/\w+/);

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

    // Cleanup
    await page.goto('/assets');
    await deleteAsset(page, assetName);
  });
});

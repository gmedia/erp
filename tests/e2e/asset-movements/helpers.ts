import { Page, expect } from '@playwright/test';
import { sendJson } from '../business-flows/helpers';
import { expectResponseOk, selectAsyncOption } from '../helpers';

export async function pickFirstAsyncOption(page: Page, searchText?: string): Promise<void> {
  const list = page.locator('[role="listbox"]:visible, ul[aria-busy]:visible').last();
  await expect(list).toBeVisible({ timeout: 10000 });

  const searchInput = page.locator('input[placeholder="Search..."]:visible').last();
  if (searchText && (await searchInput.isVisible().catch(() => false))) {
    await searchInput.fill(searchText);
  }

  const option = list.locator('[role="option"], button').first();
  await expect(option).toBeVisible({ timeout: 10000 });
  await option.click({ force: true });
  await expect(list).toBeHidden({ timeout: 5000 }).catch(() => null);
}

export interface AssetMovementFixture {
  assetName: string;
  branchName: string;
  locationName: string;
}

function uniqueSuffix(): string {
  return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

/**
 * Create the asset, destination branch, and location needed by a transfer
 * movement through the API so the spec never depends on seed rows or on
 * branches created by other specs.
 */
export async function createAssetMovementFixture(page: Page): Promise<AssetMovementFixture> {
  const suffix = uniqueSuffix();
  const branchName = `Cabang Mutasi ${suffix}`;
  const branch = await sendJson(page, 'POST', '/api/branches', {
    name: branchName,
  });
  expect(branch.status, JSON.stringify(branch.json)).toBe(201);
  const branchId = Number((branch.json.data as { id: number }).id);

  const locationName = `Lokasi Mutasi ${suffix}`;
  const location = await sendJson(page, 'POST', '/api/asset-locations', {
    branch_id: branchId,
    code: `MUT-LOC-${suffix}`,
    name: locationName,
  });
  expect(location.status, JSON.stringify(location.json)).toBe(201);
  const locationId = Number((location.json.data as { id: number }).id);

  const category = await sendJson(page, 'POST', '/api/asset-categories', {
    code: `MUT-CAT-${suffix}`,
    name: `Kategori Mutasi ${suffix}`,
    useful_life_months_default: 36,
  });
  expect(category.status, JSON.stringify(category.json)).toBe(201);
  const categoryId = Number((category.json.data as { id: number }).id);

  const assetName = `Aset Mutasi ${suffix}`;
  const asset = await sendJson(page, 'POST', '/api/assets', {
    asset_code: `MUT-AST-${suffix}`,
    name: assetName,
    asset_category_id: categoryId,
    branch_id: branchId,
    asset_location_id: locationId,
    purchase_date: new Date().toISOString().slice(0, 10),
    purchase_cost: 1500000,
    currency: 'IDR',
    status: 'active',
    depreciation_method: 'straight_line',
    useful_life_months: 36,
    salvage_value: 0,
  });
  expect(asset.status, JSON.stringify(asset.json)).toBe(201);

  return { assetName, branchName, locationName };
}

// ---------------------------------------------------
// Asset Movement helpers
// ---------------------------------------------------

/**
 * Create a new asset movement via the UI.
 */
export async function createAssetMovement(
  page: Page,
  overrides: Partial<{
    asset_id: string; // This can be the name or code
    movement_type: string; // Transfer, Assign, Return, Dispose, Adjustment
    to_branch_id: string;
    to_location_id: string;
    to_department_id: string;
    to_employee_id: string;
    reference: string;
    notes: string;
  }> = {}
): Promise<string> {
  await page.goto('/asset-movements');

  // Open the "Add Movement" dialog
  await page.getByRole('button', { name: /Add/i }).click();
  const dialog = page.getByRole('dialog', { name: /movement/i });
  await expect(dialog).toBeVisible();

  // Select Asset (AsyncSelect)
  if (overrides.asset_id) {
    await selectAsyncOption(
      page,
      dialog.getByRole('combobox', { name: 'Asset', exact: true }),
      overrides.asset_id,
    );
  } else {
    const assetTrigger = dialog.locator('button').filter({ hasText: /Select asset/i });
    await assetTrigger.click();
    await pickFirstAsyncOption(page);
  }

  // Select Movement Type (Select)
  // Default is usually 'Transfer'
  const targetType = overrides.movement_type ?? 'Transfer';
  
  // Only change type if necessary or if override provided
  // Note: The dialog might default to one type. We should ensure we select the right one.
  const typeTrigger = dialog.locator('button').filter({ hasText: /Transfer|Assign|Return|Dispose|Adjustment/i }).first();
  await typeTrigger.click();
  
  // Use regex to match the label starting with the type name (e.g., "Transfer (Location Change)")
  // Using explicit known types to be safe
  const typeRegex = new RegExp(`${targetType}`, 'i');
  await page.getByRole('option', { name: typeRegex }).first().click();
  

  // Handle specific fields based on movement type
  if (targetType.toLowerCase() === 'transfer') {
    // Branch
    if (overrides.to_branch_id) {
      await selectAsyncOption(
        page,
        dialog.getByRole('combobox', { name: 'To Branch', exact: true }),
        overrides.to_branch_id,
      );
    } else {
      const branchTrigger = dialog.locator('button').filter({ hasText: /Select destination branch/i });
      await branchTrigger.click();
      await pickFirstAsyncOption(page);
    }

    // Location
    if (overrides.to_location_id) {
      await selectAsyncOption(
        page,
        dialog.getByRole('combobox', { name: 'To Location', exact: true }),
        overrides.to_location_id,
      );
    } else {
      const locationTrigger = dialog.locator('button').filter({ hasText: /Select destination location/i });
      await locationTrigger.click();
      await pickFirstAsyncOption(page);
    }
    await expect(dialog.getByRole('combobox', { name: /To Location/i })).not.toContainText(/Select destination location/i);
  } else if (targetType.toLowerCase() === 'assign') {
    // Department
    if (overrides.to_department_id) {
      await selectAsyncOption(
        page,
        dialog.getByRole('combobox', { name: 'To Department', exact: true }),
        overrides.to_department_id,
      );
    } else {
      const deptTrigger = dialog.locator('button').filter({ hasText: /Select department/i });
      await deptTrigger.click();
      await pickFirstAsyncOption(page);
    }

    // Employee
    if (overrides.to_employee_id) {
      await selectAsyncOption(
        page,
        dialog.getByRole('combobox', { name: 'To Employee', exact: true }),
        overrides.to_employee_id,
      );
    } else {
      const empTrigger = dialog.locator('button').filter({ hasText: /Select employee/i });
      await empTrigger.click();
      await pickFirstAsyncOption(page);
    }
  }

  const reference = overrides.reference ?? `MOV-${Date.now()}`;
  await dialog.locator('input[name="reference"]').fill(reference);

  if (overrides.notes) {
    await dialog.locator('textarea[name="notes"]').fill(overrides.notes);
  }

  // Submit
  const createResponsePromise = page.waitForResponse(
    (response) =>
      response.url().includes('/api/asset-movements') &&
      response.request().method() === 'POST',
  );
  const submitBtn = dialog.getByRole('button', { name: /Record Movement/i }).last();
  await submitBtn.click();
  await expectResponseOk(await createResponsePromise);

  // Wait for dialog to disappear
  await expect(dialog).not.toBeVisible({ timeout: 15000 });

  await searchAssetMovement(page, reference);
  await expect(page.getByText(reference).first()).toBeVisible({ timeout: 10000 });

  return reference; // Return reference as identifier
}

/**
 * Search for an asset movement.
 * Uses passive wait pattern.
 */
export async function searchAssetMovement(page: Page, query: string): Promise<void> {
  const searchInput = page.getByPlaceholder(/Search/i).first();
  await expect(searchInput).toBeVisible();
  const normalizedQuery = query.trim();
  if ((await searchInput.inputValue()).trim() === normalizedQuery) {
    return;
  }

  const responsePromise = page.waitForResponse(
    (response) =>
      response.url().includes('/api/asset-movements') &&
      response.request().method() === 'GET',
  );
  await searchInput.clear();
  await searchInput.fill(normalizedQuery);
  await searchInput.press('Enter');
  await expectResponseOk(await responsePromise);
  // Passive wait: don't assert visibility of results here to allow "delete" tests to verify absence
}

/**
 * Edit an existing asset movement by reference.
 */
export async function editAssetMovement(
  page: Page,
  reference: string,
  updates: Record<string, string>,
): Promise<void> {
  await searchAssetMovement(page, reference);

  const row = page.locator('tbody tr').filter({ hasText: reference }).first();
  await expect(row).toBeVisible();

  await row.getByRole('button', { name: /Actions/i }).click();
  await page.getByRole('menuitem', { name: /Edit/i }).click();

  const dialog = page.getByRole('dialog', { name: /Edit Movement/i });
  await expect(dialog).toBeVisible();

  if (updates.reference) {
    await dialog.locator('input[name="reference"]').fill(updates.reference);
  }

  if (updates.notes) {
    await dialog.locator('textarea[name="notes"]').fill(updates.notes);
  }

  const updateResponsePromise = page.waitForResponse(
    (response) =>
      response.url().includes('/api/asset-movements') &&
      ['PUT', 'PATCH', 'POST'].includes(response.request().method()),
    { timeout: 15000 },
  );

  await dialog
    .getByRole('button', { name: /Update Movement|Record Movement|Update|Save/i })
    .last()
    .click();
  await expectResponseOk(await updateResponsePromise);
  await expect(dialog).not.toBeVisible({ timeout: 15000 });
}

/**
 * Delete an asset movement.
 */
export async function deleteAssetMovement(page: Page, reference: string): Promise<void> {
  await searchAssetMovement(page, reference);
  
  // Find row by reference
  // Note: Reference column might be combined in one cell or separate. 
  // Based on columns, ref/notes is one column.
  const row = page.locator('tbody tr').filter({ hasText: reference }).first();
  await expect(row).toBeVisible();

  const actionsBtn = row.getByRole('button', { name: /Actions/i });
  await actionsBtn.click();

  const deleteItem = page.getByRole('menuitem', { name: /Delete/i });
  await deleteItem.click();

  const confirmBtn = page.getByRole('button', { name: /Delete/i }).last();
  await confirmBtn.click();

  await expect(row).not.toBeVisible();
}

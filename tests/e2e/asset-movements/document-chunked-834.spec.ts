import { expect, test, type Page } from '@playwright/test';

import { login } from '../helpers';
import { pickFirstAsyncOption } from './helpers';

const VIEWPORTS = [
  { label: '390', width: 390, height: 844 },
  { label: '1280', width: 1280, height: 800 },
];

const PDF_BYTES = Buffer.from('%PDF-1.4 chunked movement proof');

test.beforeEach(async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

for (const viewport of VIEWPORTS) {
  test.describe(`dokumen pendukung mutasi @${viewport.label}`, () => {
    test.beforeEach(async ({ page }) => {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await login(page);
      await page.goto('/asset-movements');
    });

    test('mengunggah dokumen lewat chunk upload, menyimpan, dan menampilkannya di detail (id)', async ({ page }) => {
      const reference = `DOC-834-${viewport.label}-${Date.now()}`;
      const fileName = `bukti-${viewport.label}-${Date.now()}.pdf`;

      await openCreateDialog(page);
      await pickAdjustmentWithAsset(page);
      await page.getByRole('dialog').locator('input[name="reference"]').fill(reference);

      const complete = page.waitForResponse(
        (response) =>
          /\/api\/uploads\/[^/]+\/complete$/.test(response.url()) &&
          response.request().method() === 'POST',
      );
      await page.getByRole('dialog').locator('input[type="file"]').setInputFiles({
        name: fileName,
        mimeType: 'application/pdf',
        buffer: PDF_BYTES,
      });
      expect((await complete).ok()).toBeTruthy();
      await expect(page.getByText(`Siap: ${fileName}`)).toBeVisible();

      const submit = page.waitForResponse(
        (response) =>
          response.url().includes('/api/asset-movements') &&
          response.request().method() === 'POST',
      );
      await page.getByRole('dialog').getByRole('button', { name: /Record Movement|Catat/i }).last().click();
      const response = await submit;
      expect(response.ok()).toBeTruthy();
      expect(response.request().postData() ?? '').toContain('document_upload_id');
      expect(response.request().postData() ?? '').not.toContain('name="document"');

      await expect(page.getByRole('dialog').first()).not.toBeVisible({ timeout: 15000 });

      await searchByReference(page, reference);
      await openDetail(page, reference);

      const dialog = page.getByRole('dialog');
      await expect(dialog.getByText(fileName)).toBeVisible();
      await expect(dialog.getByRole('link', { name: fileName })).toHaveAttribute(
        'href',
        /asset-movements\/documents\//,
      );
    });
  });
}

async function openCreateDialog(page: Page): Promise<void> {
  await page.getByRole('button', { name: /Tambah/i }).first().click();
  await expect(page.getByRole('dialog', { name: /Catat Pergerakan/i })).toBeVisible();
}

async function pickAdjustmentWithAsset(page: Page): Promise<void> {
  const dialog = page.getByRole('dialog');
  await dialog.locator('button').filter({ hasText: /Pilih aset/i }).click();
  await pickFirstAsyncOption(page);

  await dialog.locator('button').filter({ hasText: /Transfer|Adjustment|Penyesuaian/i }).first().click();
  await page.getByRole('option', { name: /Penyesuaian|Adjustment/i }).first().click();
}

async function searchByReference(page: Page, reference: string): Promise<void> {
  const search = page.getByTestId('search-input');
  await expect(search).toBeVisible();
  const listed = page.waitForResponse(
    (response) =>
      response.url().includes('/api/asset-movements') &&
      response.url().includes(`search=${encodeURIComponent(reference)}`) &&
      response.request().method() === 'GET',
  );
  await search.fill(reference);
  await search.press('Enter');
  await listed;
}

async function openDetail(page: Page, reference: string): Promise<void> {
  // Referensi tidak ditampilkan di kartu ponsel (Ref/Notes mobile: hidden), jadi
  // target dipilih setelah pencarian referensi unik yang menyisakan satu hasil.
  const card = page.getByTestId('mobile-card').first();
  const row = page.locator('tbody tr').first();
  await expect(card.or(row)).toBeVisible({ timeout: 20000 });

  if (await card.isVisible()) {
    await card.click();
  } else {
    await row.getByRole('button').last().click();
    await page.getByRole('menuitem', { name: 'View' }).click();
  }
  await expect(page.getByRole('dialog').getByText(reference)).toBeVisible({ timeout: 20000 });
}

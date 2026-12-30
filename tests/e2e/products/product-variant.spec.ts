import { expect, test } from '@playwright/test';

import { expectResponseOk, login, searchAndWaitForApi } from '../helpers';

test.describe('Varian produk', () => {
    test('varian dibuat dari produk yang ada dan bisa dipilih di pesanan pembelian', async ({
        page,
    }) => {
        test.setTimeout(120000);

        await login(page);
        const suffix =
            `${Date.now().toString(36)}${Math.floor(Math.random() * 1000)}`.toUpperCase();
        const product = await page.evaluate(async (code) => {
            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                Authorization: `Bearer ${localStorage.getItem('api_token')}`,
            };
            const post = async (url: string, body: object) => {
                const response = await fetch(url, {
                    method: 'POST',
                    headers,
                    body: JSON.stringify(body),
                });
                if (!response.ok) throw new Error(await response.text());
                return (await response.json()).data;
            };
            const unit = await post('/api/units', { name: `Potong ${code}` });
            const category = await post('/api/product-categories', {
                name: `Pakaian ${code}`,
            });
            return post('/api/products', {
                code: `KAOS-${code}`,
                name: `Kaos Polos ${code}`,
                type: 'purchased_good',
                product_category_id: category.id,
                unit_id: unit.id,
                cost: 35000,
                selling_price: 60000,
                billing_model: 'one_time',
                status: 'active',
            });
        }, suffix);

        const searchProducts = (text: string) =>
            searchAndWaitForApi(
                page,
                page.getByPlaceholder(/search/i).first(),
                text,
                '/api/products',
            );

        await page.goto('/products');
        await searchProducts(product.code);
        const row = page.locator('tbody tr').filter({ hasText: product.name });
        await expect(row).toHaveCount(1);
        await row.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: 'Create variants' }).click();

        // Dua opsi: Ukuran S/M dan Warna Hitam/Putih; produk yang ada adalah S / Hitam.
        const dialog = page.getByRole('dialog', { name: 'Create variants' });
        await dialog.getByRole('button', { name: 'Add option' }).click();
        const options = dialog.getByTestId('product-variant-option');
        for (const [index, name, values] of [
            [0, 'Ukuran', ['S', 'M']],
            [1, 'Warna', ['Hitam', 'Putih']],
        ] as const) {
            const option = options.nth(index);
            await option.getByLabel(`Option ${index + 1}`).fill(name);
            for (const value of values) {
                await option.getByLabel('Values', { exact: true }).fill(value);
                await option
                    .getByLabel('Values', { exact: true })
                    .press('Enter');
                await expect(
                    option.getByRole('button', {
                        name: `Remove ${value}`,
                        exact: true,
                    }),
                ).toBeVisible();
            }
        }
        for (const [name, value] of [
            ['Ukuran', 'S'],
            ['Warna', 'Hitam'],
        ]) {
            await dialog.getByRole('combobox', { name }).click();
            await page
                .getByRole('option', { name: value, exact: true })
                .click();
        }

        const rows = dialog.getByTestId('product-variant-row');
        await expect(rows).toHaveCount(4);
        await expect(rows.filter({ hasText: 'Already exists' })).toHaveCount(1);
        await expect(dialog.getByLabel('Code for M / Hitam')).toHaveValue(
            `${product.code}-M-HIT`,
        );

        // S / Putih tidak dijual; kode M / Putih diganti sendiri.
        await dialog
            .getByRole('checkbox', { name: 'Create S / Putih' })
            .click();
        const customCode = `KP-${suffix}-MP`;
        await dialog.getByLabel('Code for M / Putih').fill(customCode);

        const saved = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/products/${product.ulid}/variants`,
        );
        await dialog.getByRole('button', { name: 'Save variants (2)' }).click();
        const response = await saved;
        await expectResponseOk(response);
        expect((await response.json()).meta.created_count).toBe(2);
        await expect(dialog).toBeHidden();

        // Detail varian menampilkan kombinasinya dan varian lain.
        await searchProducts(customCode);
        const variantRow = page
            .locator('tbody tr')
            .filter({ hasText: customCode });
        await expect(variantRow).toHaveCount(1);
        await variantRow.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: 'View' }).click();
        const detail = page.getByRole('dialog');
        await expect(detail).toContainText('Ukuran: M, Warna: Putih');
        const siblings = detail
            .getByTestId('product-variants')
            .locator('tbody tr');
        await expect(siblings).toHaveCount(2);
        await expect(
            siblings.filter({ hasText: `${product.code}-M-HIT` }),
        ).toHaveCount(1);

        // Pemilih produk menampilkan varian sebagai produk tersendiri.
        const variantName = `${product.name} - M / Putih`;
        await page.goto('/purchase-orders');
        await page.getByRole('button', { name: /^Add$/i }).first().click();
        await page
            .getByRole('dialog', { name: /Add New Purchase Order/i })
            .getByRole('button', { name: /Add Item/i })
            .click();
        const item = page.getByRole('dialog', { name: /^Add Item$/i });
        await item.getByRole('combobox', { name: 'Product' }).click();
        await page.getByPlaceholder('Search...').fill(variantName);
        await page
            .locator('li')
            .filter({ hasText: variantName })
            .first()
            .click();
        await expect(
            item.getByRole('combobox', { name: 'Product' }),
        ).toContainText(variantName);
    });
});

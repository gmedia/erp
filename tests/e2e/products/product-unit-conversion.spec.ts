import { expect, test } from '@playwright/test';

import { login } from '../helpers';

test.describe('Satuan tambahan produk', () => {
    test('satuan tambahan tersimpan dan ditawarkan di pesanan pembelian', async ({
        page,
    }) => {
        test.setTimeout(120000);

        await login(page);
        const suffix = Date.now().toString(36).toUpperCase();
        const product = await page.evaluate(async (code) => {
            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                Authorization: `Bearer ${localStorage.getItem('api_token')}`,
            };
            const get = async (url: string) =>
                (await (await fetch(url, { headers })).json()).data;
            const post = async (url: string, body: object) => {
                const response = await fetch(url, {
                    method: 'POST',
                    headers,
                    body: JSON.stringify(body),
                });
                if (!response.ok) throw new Error(await response.text());
                return (await response.json()).data;
            };
            const piece = await post('/api/units', { name: `Botol ${code}` });
            const box = await post('/api/units', { name: `Dus ${code}` });
            const [category] = await get('/api/product-categories?per_page=1');
            const name = `Air Mineral ${code}`;
            await post('/api/products', {
                code: `BRG-${code}`,
                name,
                type: 'purchased_good',
                product_category_id: category.id,
                unit_id: piece.id,
                cost: 2500,
                selling_price: 4000,
                billing_model: 'one_time',
                status: 'active',
            });
            return { name, piece: piece.name, box: box.name };
        }, suffix);

        // Daftarkan 1 dus = 24 botol lewat formulir produk.
        await page.goto('/products');
        await page
            .getByPlaceholder(/search/i)
            .first()
            .fill(product.name);
        const row = page.locator('tbody tr').filter({ hasText: product.name });
        await expect(row).toHaveCount(1);
        await row.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const form = page.getByRole('dialog', { name: /Edit Product/i });
        await form.getByRole('button', { name: 'Add unit' }).click();
        const conversion = form.getByTestId('product-unit-conversion');
        await conversion.getByRole('combobox').click();
        await page.getByPlaceholder('Search...').fill(product.box);
        await page
            .getByRole('option', { name: product.box })
            .or(page.locator('li').filter({ hasText: product.box }))
            .first()
            .click();
        await conversion.getByLabel('Contents in stock units').fill('24');

        const saved = page.waitForResponse(
            (response) =>
                response.url().includes('/api/products/') &&
                response.request().method() === 'PUT',
        );
        await form.locator('button[type="submit"]').click();
        const body = await (await saved).json();
        expect(body.data.unit_conversions).toHaveLength(1);
        expect(body.data.unit_conversions[0].factor).toBe('24.0000');

        // Di pesanan pembelian: satuan stok terisi otomatis, dan hanya satuan produk ini yang ditawarkan.
        await page.goto('/purchase-orders');
        await page.getByRole('button', { name: /^Add$/i }).first().click();
        await page
            .getByRole('dialog', { name: /Add New Purchase Order/i })
            .getByRole('button', { name: /Add Item/i })
            .click();
        const item = page.getByRole('dialog', { name: /^Add Item$/i });
        await item.getByRole('combobox', { name: 'Product' }).click();
        await page.getByPlaceholder('Search...').fill(product.name);
        await page
            .locator('li')
            .filter({ hasText: product.name })
            .first()
            .click();

        const unit = item.getByRole('combobox', { name: 'Unit' });
        await expect(unit).toContainText(product.piece);
        await unit.click();
        const boxOption = page
            .locator('li')
            .filter({ hasText: `${product.box} (contains 24)` });
        await expect(boxOption).toHaveCount(1);
        await expect(page.locator('ul[aria-busy="false"] > li')).toHaveCount(2);
        await boxOption.click();
        await expect(unit).toContainText(`${product.box} (contains 24)`);
    });
});

import { expect, test } from '@playwright/test';

import { firstId, sendJson } from '../business-flows/helpers';
import { expectResponseOk, login } from '../helpers';

type Created = { data: { id: number; name: string } };

test.describe('Menjual dalam satuan tambahan', () => {
    test('pesanan menawarkan satuan produk dan menghitung harga per dus', async ({
        page,
    }) => {
        test.setTimeout(120000);

        await login(page);
        const suffix = `${Date.now().toString(36)}${Math.floor(Math.random() * 1000)}`;
        const create = async (path: string, body: object) => {
            const { status, json } = await sendJson(page, 'POST', path, body);
            expect(status, JSON.stringify(json)).toBe(201);
            return (json as unknown as Created).data;
        };
        const bottle = await create('/api/units', { name: `Botol ${suffix}` });
        const box = await create('/api/units', { name: `Dus ${suffix}` });
        const product = await create('/api/products', {
            code: `BRG-${suffix}`,
            name: `Air Mineral ${suffix}`,
            type: 'finished_good',
            product_category_id: await firstId(
                page,
                '/api/product-categories?per_page=1',
            ),
            unit_id: bottle.id,
            unit_conversions: [{ unit_id: box.id, factor: '24' }],
            cost: 2500,
            selling_price: 4000,
            billing_model: 'one_time',
            status: 'active',
        });

        await page.goto('/sales-orders');
        await page.getByTestId('add-button').click();
        const form = page.getByRole('dialog', { name: /Add Sales Order/i });
        for (const field of ['Customer', 'Branch']) {
            await form.getByRole('combobox', { name: field }).click();
            await page
                .getByRole('listitem')
                .first()
                .getByRole('button')
                .click();
        }

        await form.getByRole('button', { name: /Add Item/i }).click();
        const item = page.getByRole('dialog', { name: /^Add Item$/i });
        await item.getByRole('combobox', { name: 'Product' }).click();
        await page.getByPlaceholder('Search...').fill(product.name);
        await page
            .locator('li')
            .filter({ hasText: product.name })
            .first()
            .click();

        // Satuan stok terisi otomatis dengan harga per botol.
        const unit = item.getByRole('combobox', { name: 'Unit' });
        const unitPrice = item.getByLabel('Unit Price');
        await expect(unit).toContainText(bottle.name);
        await expect(unitPrice).toHaveValue('4000');

        // Hanya satuan milik produk ini yang ditawarkan; harga mengikuti isi dus.
        await unit.click();
        const boxOption = page
            .locator('li')
            .filter({ hasText: `${box.name} (contains 24)` });
        await expect(boxOption).toHaveCount(1);
        await expect(page.locator('ul[aria-busy="false"] > li')).toHaveCount(2);
        const resolved = page.waitForResponse(
            (response) =>
                response.url().includes('/api/product-prices/resolve') &&
                response.url().includes(`unit_id=${box.id}`),
        );
        await boxOption.click();
        await expectResponseOk(await resolved);
        await expect(unitPrice).toHaveValue('96000');

        await item.getByLabel('Quantity').fill('3');
        await item.locator('button[type="submit"]').click();
        await expect(item).toBeHidden();

        const saved = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/api/sales-orders' &&
                response.request().method() === 'POST',
        );
        await form.locator('button[type="submit"]').click();
        const response = await saved;
        await expectResponseOk(response);
        const [line] = (await response.json()).data.items;

        expect(line.unit_id).toBe(box.id);
        expect(line.conversion_factor).toBe('24.0000');
        expect(line.quantity).toBe('3.00');
        expect(line.unit_price).toBe('96000.00');
        expect(line.line_total).toBe('288000.00');
    });
});

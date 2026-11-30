import { expect, test } from '@playwright/test';
import { openModule } from '../helpers';

test.describe('DataTable layout di mobile (390px)', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('halaman pilot Karyawan memakai kartu tanpa geser horizontal', async ({
        page,
    }) => {
        await openModule(page, '/employees', '/api/employees');

        await expect(page.getByTestId('mobile-card').first()).toBeVisible();
        await expect(page.locator('table')).toHaveCount(0);

        const viewport = await page.evaluate(
            () => document.documentElement.clientWidth,
        );
        const documentOverflow = await page.evaluate(
            () => document.documentElement.scrollWidth,
        );
        expect(documentOverflow).toBeLessThanOrEqual(viewport + 1);

        const action = page
            .getByTestId('mobile-card-actions')
            .first()
            .locator('button');
        await expect(action).toBeVisible();
        const actionBox = await action.boundingBox();
        expect(actionBox).not.toBeNull();
        if (!actionBox) return;
        expect(actionBox.x + actionBox.width).toBeLessThanOrEqual(viewport + 1);
    });
});

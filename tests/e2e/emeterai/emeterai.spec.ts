import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { login } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * E2E e-Meterai (T7B2-PR5, #1624).
 *
 * Data demo dipulihkan lewat DemoEmeteraiSeeder sebelum setiap test agar status
 * meterai dan konfigurasi konektor deterministik. PDF diunggah lewat
 * ChunkedFileInput (hidden file input), bukan multipart langsung.
 */

const PAGE_URL = '/emeterai';
const STAMPED_SERIAL = 'SN-EMTR-2026-000184';
const VOIDED_SERIAL = 'SN-EMTR-2026-000157';
const VALID_PDF =
    '%PDF-1.7\n% source document\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n';

function resetDemo(): void {
    const php = [
        `\\App\\Models\\EmeteraiConfig::query()->update(['endpoint_url' => null, 'client_id' => null, 'api_key_encrypted' => null]);`,
        `\\Illuminate\\Support\\Facades\\Artisan::call('db:seed', ['--class' => \\Database\\Seeders\\DemoEmeteraiSeeder::class, '--force' => true]);`,
    ].join('\n');
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { stdio: 'ignore' },
    );
}

async function preparePage(page: Page): Promise<void> {
    resetDemo();
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openEmeterai(page: Page): Promise<void> {
    const stamps = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/emeterai/stamps' &&
            response.request().method() === 'GET',
    );
    await page.goto(PAGE_URL);
    expect((await stamps).status()).toBe(200);
    await expect(
        page.getByRole('heading', { level: 1, name: 'e-Meterai' }),
    ).toBeVisible();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(
        overflow,
        'no horizontal page overflow at 390x844',
    ).toBeLessThanOrEqual(1);

    const list = page.getByTestId('mobile-card-list');
    if ((await list.count()) > 0) {
        const listOverflow = await list.evaluate(
            (element) => element.scrollWidth - element.clientWidth,
        );
        expect(
            listOverflow,
            'mobile card list fits viewport',
        ).toBeLessThanOrEqual(1);
    }
}

test.describe('e-Meterai desktop (1280x800)', () => {
    test.use({ viewport: { width: 1280, height: 800 }, colorScheme: 'light' });

    test.beforeEach(async ({ page }) => {
        await preparePage(page);
    });

    test('shows seeded stamps, tabular amounts, downloads PDF, prefills from eligible, and voids with a reason', async ({
        page,
    }) => {
        await openEmeterai(page);

        const stampedRow = page
            .getByRole('row')
            .filter({ hasText: STAMPED_SERIAL });
        await expect(stampedRow).toBeVisible();
        await expect(
            stampedRow.getByText('Stamped', { exact: true }),
        ).toBeVisible();
        await expect(
            stampedRow.getByText('UU 10/2020 mandatory', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Draft', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page.getByText('Failed', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page.getByText('Voluntary', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: VOIDED_SERIAL }),
        ).toContainText('Voided');

        const cells = stampedRow.locator('td');
        const nominal = await cells
            .nth(1)
            .locator('div')
            .first()
            .evaluate((el) => {
                const style = getComputedStyle(el);
                return {
                    variant: style.fontVariantNumeric,
                    align: style.textAlign,
                };
            });
        const duty = await cells
            .nth(2)
            .locator('div')
            .first()
            .evaluate((el) => {
                const style = getComputedStyle(el);
                return {
                    variant: style.fontVariantNumeric,
                    align: style.textAlign,
                };
            });
        expect(nominal.variant).toContain('tabular-nums');
        expect(nominal.align).toBe('right');
        expect(duty.variant).toContain('tabular-nums');
        expect(duty.align).toBe('right');

        await stampedRow.getByRole('button', { name: 'Actions' }).click();
        const downloadPromise = page.waitForEvent('download');
        await page
            .getByRole('menuitem', { name: 'Download PDF', exact: true })
            .click();
        const download = await downloadPromise;
        expect(download.suggestedFilename()).toContain('stamped.pdf');

        await stampedRow.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'Void', exact: true }).click();
        const dialog = page.getByRole('dialog', {
            name: 'Void e-Meterai Stamp',
        });
        await expect(dialog).toBeVisible();
        const submit = dialog.getByRole('button', {
            name: 'Void Stamp',
            exact: true,
        });
        await expect(submit).toBeDisabled();
        await dialog
            .locator('#emeterai-void')
            .fill('Pembatalan dokumen karena revisi penerbit');
        await expect(submit).toBeEnabled();
        const voided = page.waitForResponse(
            (response) =>
                /^\/api\/emeterai\/stamps\/[^/]+\/void$/.test(
                    new URL(response.url()).pathname,
                ) && response.request().method() === 'POST',
        );
        await submit.click();
        expect((await voided).status()).toBe(200);
        await expect(dialog).toBeHidden();
        await expect(
            stampedRow.getByText('Voided', { exact: true }),
        ).toBeVisible();

        await page.getByRole('tab', { name: 'Eligible Documents' }).click();
        const useButton = page
            .getByRole('button', { name: 'Use for Stamp', exact: true })
            .first();
        await expect(useButton).toBeVisible();
        await useButton.click();
        const newDialog = page.getByRole('dialog', {
            name: 'Stamp a Document',
        });
        await expect(newDialog).toBeVisible();
        await expect(newDialog.locator('#emeterai-doc')).not.toBeEmpty();
        await newDialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click();
        await expect(newDialog).toBeHidden();
    });

    test('uploads the source PDF in chunks and keeps the connector fail-closed while disabled', async ({
        page,
    }) => {
        await openEmeterai(page);
        await page.getByRole('tab', { name: 'Eligible Documents' }).click();
        await page
            .getByRole('button', { name: 'Use for Stamp', exact: true })
            .first()
            .click();
        const dialog = page.getByRole('dialog', { name: 'Stamp a Document' });
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('#emeterai-doc')).not.toBeEmpty();

        const complete = page.waitForResponse(
            (response) =>
                /\/api\/uploads\/[^/]+\/complete$/.test(
                    new URL(response.url()).pathname,
                ) && response.request().method() === 'POST',
        );
        await page.locator('#emeterai-pdf').setInputFiles({
            name: 'dokumen-sumber.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from(VALID_PDF),
        });
        expect((await complete).status()).toBe(200);

        const submit = dialog.getByRole('button', {
            name: 'Stamp Document',
            exact: true,
        });
        await expect(submit).toBeEnabled();
        const rejected = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/api/emeterai/stamps' &&
                response.request().method() === 'POST',
        );
        await submit.click();
        expect((await rejected).status()).toBe(422);
        await expect(dialog).toBeVisible();
        await dialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click();
        await expect(dialog).toBeHidden();
    });

    test('updates connector configuration while keeping the connector disabled', async ({
        page,
    }) => {
        await openEmeterai(page);
        const configLoaded = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/api/emeterai/config' &&
                response.request().method() === 'GET',
        );
        await page
            .getByRole('tab', { name: 'Connector Configuration' })
            .click();
        expect((await configLoaded).status()).toBe(200);

        await expect(page.locator('#emeterai-driver')).toContainText(
            'Disabled',
        );
        await expect(
            page.locator('#emeterai-threshold_amount_idr'),
        ).toHaveValue('5000000.0000');
        await expect(
            page.locator('#emeterai-stamp_duty_amount_idr'),
        ).toHaveValue('10000.0000');
        await expect(
            page.getByText('No API key stored', { exact: true }),
        ).toBeVisible();
        await expect(page.locator('#emeterai-is_active')).toHaveAttribute(
            'aria-checked',
            'false',
        );

        await page.locator('#emeterai-client_id').fill('erp-emeterai-client');
        await page.locator('#emeterai-threshold_amount_idr').fill('5500000');
        const saved = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/api/emeterai/config' &&
                response.request().method() === 'PUT',
        );
        await page
            .getByRole('button', { name: 'Save Configuration', exact: true })
            .click();
        expect((await saved).status()).toBe(200);
        await expect(page.locator('#emeterai-client_id')).toHaveValue(
            'erp-emeterai-client',
        );
        await expect(page.locator('#emeterai-driver')).toContainText(
            'Disabled',
        );
        await expect(page.locator('#emeterai-is_active')).toHaveAttribute(
            'aria-checked',
            'false',
        );

        const token = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        const response = await page.request.get('/api/emeterai/config', {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${token}`,
            },
        });
        expect(response.ok()).toBeTruthy();
        const config = (
            (await response.json()) as { data: Record<string, unknown> }
        ).data;
        expect(config.driver).toBe('disabled');
        expect(config.client_id).toBe('erp-emeterai-client');
        expect(config.is_active).toBe(false);
    });
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`e-Meterai mobile 390x844 (${scheme})`, () => {
        test.use({
            viewport: { width: 390, height: 844 },
            colorScheme: scheme,
        });

        test.beforeEach(async ({ page }) => {
            await preparePage(page);
        });

        test('shows seeded stamp cards with tabular amounts and zero horizontal overflow', async ({
            page,
        }) => {
            await openEmeterai(page);
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');
            await expect(page.getByTestId('mobile-card-list')).toBeVisible();

            const card = page
                .getByTestId('mobile-card')
                .filter({ hasText: STAMPED_SERIAL });
            await expect(card).toBeVisible();
            await expect(
                card.getByText('Stamped', { exact: true }),
            ).toBeVisible();
            await expect(
                card.getByText('UU 10/2020 mandatory', { exact: true }),
            ).toBeVisible();
            await expect(page.getByText(VOIDED_SERIAL)).toBeVisible();
            await expect(
                page
                    .getByTestId('mobile-card')
                    .filter({ hasText: 'Voluntary' }),
            ).toBeVisible();

            const amountStyle = await page
                .getByTestId('mobile-card-amount')
                .first()
                .evaluate((el) => {
                    const style = getComputedStyle(el);
                    return {
                        variant: style.fontVariantNumeric,
                        align: style.textAlign,
                    };
                });
            expect(amountStyle.variant).toContain('tabular-nums');
            expect(amountStyle.align).toBe('right');
            await expectNoHorizontalOverflow(page);

            const configLoaded = page.waitForResponse(
                (response) =>
                    new URL(response.url()).pathname ===
                        '/api/emeterai/config' &&
                    response.request().method() === 'GET',
            );
            await page
                .getByRole('tab', { name: 'Connector Configuration' })
                .click();
            expect((await configLoaded).status()).toBe(200);
            await expect(page.locator('#emeterai-driver')).toContainText(
                'Disabled',
            );
            await expectNoHorizontalOverflow(page);

            await page.getByRole('tab', { name: 'Eligible Documents' }).click();
            await expect(
                page
                    .getByRole('button', { name: 'Use for Stamp', exact: true })
                    .first(),
            ).toBeVisible();
            const overflow = await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            );
            expect(overflow).toBeLessThanOrEqual(1);
        });
    });
}

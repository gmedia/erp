import { expect, test, type Locator, type Page } from '@playwright/test';
import { authHeaders } from '../business-flows/helpers';
import { login } from '../helpers';

/**
 * E2E Visual BPA Rules (/bpa-rules, T8B-BPA4, #1653).
 *
 * Skenario desktop dan mobile memakai data demo DemoBpaRulesSeeder; aturan yang
 * dibuat lewat UI dilacak ULID-nya dan dihapus deterministik di `afterEach`.
 */

const PAGE_PATH = '/bpa-rules';
const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;
const CREATED_RULE_NAME = 'Notifikasi Otomatis Tagihan Varians Tinggi';

const SEEDED_RULES = [
    {
        name: 'Notifikasi Faktur Pemasok Bernilai Besar',
        event: 'supplier_bill.confirmed',
        eventLabel: 'Supplier bill confirmed',
        active: true,
    },
    {
        name: 'Eskalasi Persediaan di Bawah Titik Pesan Ulang',
        event: 'stock.below_reorder',
        eventLabel: 'Stock below reorder point',
        active: true,
    },
    {
        name: 'Peringatan Varians 3-Way Match',
        event: 'supplier_bill.match_exception',
        eventLabel: 'Supplier bill match exception',
        active: true,
    },
    {
        name: 'Tindak Lanjut Pesanan Penjualan Terkonfirmasi',
        event: 'sales_order.confirmed',
        eventLabel: 'Sales order confirmed',
        active: false,
    },
] as const;

const createdRuleUlids = new Set<string>();

function trackUiCreations(page: Page): void {
    page.on('response', (response) => {
        const request = response.request();
        if (request.method() !== 'POST' || response.status() !== 201) return;
        if (new URL(response.url()).pathname !== '/api/bpa-rules') return;
        void response
            .json()
            .then((body: { data?: { ulid?: string } }) => {
                if (body.data?.ulid) createdRuleUlids.add(body.data.ulid);
            })
            .catch(() => undefined);
    });
}

async function cleanupCreated(page: Page): Promise<void> {
    const ulids = [...createdRuleUlids];
    createdRuleUlids.clear();
    if (ulids.length === 0) return;

    const headers = await authHeaders(page);
    for (const ulid of ulids) {
        const target = `/api/bpa-rules/${ulid}`;
        const response = await page.request.fetch(target, {
            method: 'DELETE',
            headers,
        });
        expect(
            [200, 204, 404],
            `DELETE ${target} -> ${response.status()}`,
        ).toContain(response.status());
    }
}

async function preparePage(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openBpaRules(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/bpa-rules' &&
            response.request().method() === 'GET',
    );
    const catalogResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/bpa-rules/catalog' &&
            response.request().method() === 'GET',
    );
    await page.goto(PAGE_PATH);
    expect((await listResponse).status()).toBe(200);
    expect((await catalogResponse).status()).toBe(200);
    await expect(
        page.getByRole('heading', { level: 1, name: 'BPA Rules' }),
    ).toBeVisible();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const fits = await page.evaluate(
        () => document.documentElement.scrollWidth <= window.innerWidth + 1,
    );
    expect(
        fits,
        'document.documentElement.scrollWidth <= window.innerWidth + 1',
    ).toBe(true);
}

async function expectUnclipped(
    locator: Locator,
    viewport: { width: number; height: number },
): Promise<void> {
    await expect(locator).toBeVisible();
    await locator.scrollIntoViewIfNeeded();
    const box = await locator.boundingBox();
    expect(box, 'bounding box must exist').not.toBeNull();
    if (!box) return;
    expect(box.x, 'left edge within viewport').toBeGreaterThanOrEqual(-1);
    expect(box.x + box.width, 'right edge within viewport').toBeLessThanOrEqual(
        viewport.width + 1,
    );
    expect(box.y, 'top edge within viewport').toBeGreaterThanOrEqual(-1);
    expect(
        box.y + box.height,
        'bottom edge within viewport',
    ).toBeLessThanOrEqual(viewport.height + 1);
    expect(box.width, 'button has width').toBeGreaterThan(0);
    expect(box.height, 'button has height').toBeGreaterThan(0);
}

test.beforeEach(({ page }) => {
    createdRuleUlids.clear();
    trackUiCreations(page);
});

test.afterEach(async ({ page }) => {
    await cleanupCreated(page);
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`BPA rules desktop 1440x900 (${scheme})`, () => {
        test.use({
            viewport: { width: 1440, height: 900 },
            colorScheme: scheme,
        });

        test.beforeEach(async ({ page }) => {
            await preparePage(page);
        });

        test('renders seeded rules, trigger badges, execution history, and dry-run without overflow', async ({
            page,
        }) => {
            await openBpaRules(page);
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');

            for (const rule of SEEDED_RULES) {
                const row = page
                    .getByRole('row')
                    .filter({ hasText: rule.name });
                await expect(row).toBeVisible();
                const eventBadge = row.getByTitle(rule.event, {
                    exact: true,
                });
                await expect(eventBadge).toBeVisible();
                await expect(eventBadge).toHaveText(rule.eventLabel);
                await expect(
                    row.getByText(rule.event, { exact: true }),
                ).toHaveCount(0);
                await expect(
                    row.getByText(rule.active ? 'Active' : 'Inactive', {
                        exact: true,
                    }),
                ).toBeVisible();
            }

            const seededRow = page
                .getByRole('row')
                .filter({ hasText: SEEDED_RULES[0].name });

            await seededRow.getByRole('button', { name: 'Actions' }).click();
            const executionsResponse = page.waitForResponse(
                (response) =>
                    /^\/api\/bpa-rules\/[^/]+\/executions$/.test(
                        new URL(response.url()).pathname,
                    ) && response.request().method() === 'GET',
            );
            await page
                .getByRole('menuitem', {
                    name: 'Execution History',
                    exact: true,
                })
                .click();
            expect((await executionsResponse).status()).toBe(200);
            const sheet = page.getByTestId('bpa-executions-sheet');
            await expect(sheet).toBeVisible();
            await expect(
                sheet.getByTestId('bpa-execution-row').first(),
            ).toBeVisible();
            await expect(
                sheet.getByText('Executed', { exact: true }).first(),
            ).toBeVisible();
            await expect(
                sheet
                    .getByText('Skipped (conditions)', { exact: true })
                    .first(),
            ).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(sheet).toBeHidden();

            await seededRow.getByRole('button', { name: 'Actions' }).click();
            await page
                .getByRole('menuitem', {
                    name: 'Dry-run Simulation',
                    exact: true,
                })
                .click();
            const dryRunDialog = page.getByTestId('bpa-dry-run-dialog');
            await expect(dryRunDialog).toBeVisible();
            await dryRunDialog
                .locator('#bpa-dry-run-payload')
                .fill(JSON.stringify({ grand_total: 75000000 }));
            const dryRunResponse = page.waitForResponse(
                (response) =>
                    /^\/api\/bpa-rules\/[^/]+\/dry-run$/.test(
                        new URL(response.url()).pathname,
                    ) && response.request().method() === 'POST',
            );
            await dryRunDialog.getByTestId('bpa-dry-run-submit').click();
            expect((await dryRunResponse).status()).toBe(200);
            await expect(
                dryRunDialog.getByText('Conditions matched', { exact: true }),
            ).toBeVisible();
            await expect(
                dryRunDialog.getByText(/In-app notification/).first(),
            ).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(dryRunDialog).toBeHidden();

            await expectNoHorizontalOverflow(page);
        });
    });
}

test.describe('BPA rules desktop 1440x900 create/edit/delete', () => {
    test.use({ viewport: { width: 1440, height: 900 }, colorScheme: 'light' });

    test.beforeEach(async ({ page }) => {
        await preparePage(page);
    });

    test('creates a visual rule, runs dry-run, deactivates it, and deletes it', async ({
        page,
    }) => {
        await openBpaRules(page);

        await page
            .getByRole('button', { name: 'New Rule', exact: true })
            .click();
        const dialog = page.getByTestId('bpa-rule-dialog');
        await expect(dialog).toBeVisible();

        await dialog.locator('#bpa-rule-name').fill(CREATED_RULE_NAME);
        await dialog
            .locator('#bpa-rule-description')
            .fill(
                'Memberi tahu tim keuangan saat faktur pemasok terkonfirmasi memiliki varians tinggi.',
            );

        await dialog.locator('#bpa-rule-event').click();
        await page
            .getByRole('option', {
                name: 'supplier_bill.confirmed',
                exact: true,
            })
            .click();

        await dialog.getByRole('combobox', { name: 'Field' }).nth(0).click();
        await page
            .getByRole('option', { name: 'grand_total', exact: true })
            .click();
        await dialog.getByRole('combobox', { name: 'Operator' }).nth(0).click();
        await page
            .getByRole('option', { name: 'greater than', exact: true })
            .click();
        await dialog
            .getByLabel('Value', { exact: true })
            .nth(0)
            .fill('75000000');

        await dialog
            .getByRole('button', { name: 'Add condition', exact: true })
            .click();
        await dialog.getByRole('combobox', { name: 'Field' }).nth(1).click();
        await page
            .getByRole('option', { name: 'currency', exact: true })
            .click();
        await dialog.getByLabel('Value', { exact: true }).nth(1).fill('IDR');

        await dialog
            .locator('#bpa-action-0-title')
            .fill('Tagihan pemasok varians tinggi');
        await dialog
            .locator('#bpa-action-0-message')
            .fill(
                'Tinjau faktur pemasok dengan varians tinggi sebelum jatuh tempo pembayaran.',
            );

        await dialog
            .getByRole('button', { name: 'Add action', exact: true })
            .click();
        await dialog.getByRole('combobox', { name: 'Action' }).nth(1).click();
        await page
            .getByRole('option', { name: 'Follow-up note', exact: true })
            .click();
        await dialog
            .locator('#bpa-action-1-note')
            .fill(
                'Catat tindak lanjut peninjauan faktur pemasok bervarians tinggi.',
            );

        const createResponsePromise = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/api/bpa-rules' &&
                response.request().method() === 'POST',
        );
        await dialog.getByTestId('bpa-rule-save').click();
        const createResponse = await createResponsePromise;
        expect(createResponse.status()).toBe(201);
        const created = (await createResponse.json()) as {
            data: { ulid: string; name: string; is_active: boolean };
        };
        expect(created.data.ulid).toMatch(ULID);
        expect(created.data.name).toBe(CREATED_RULE_NAME);
        expect(created.data.is_active).toBe(true);
        createdRuleUlids.add(created.data.ulid);
        await expect(dialog).toBeHidden();

        const row = page
            .getByRole('row')
            .filter({ hasText: CREATED_RULE_NAME });
        await expect(row).toBeVisible();
        await expect(
            row.getByText('Supplier bill confirmed', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            row.getByTitle('supplier_bill.confirmed', { exact: true }),
        ).toBeVisible();
        await expect(
            row.getByText('supplier_bill.confirmed', { exact: true }),
        ).toHaveCount(0);
        await expect(row.getByText('Active', { exact: true })).toBeVisible();

        await row.getByRole('button', { name: 'Actions' }).click();
        await page
            .getByRole('menuitem', { name: 'Dry-run Simulation', exact: true })
            .click();
        const dryRunDialog = page.getByTestId('bpa-dry-run-dialog');
        await expect(dryRunDialog).toBeVisible();
        await dryRunDialog
            .locator('#bpa-dry-run-payload')
            .fill(JSON.stringify({ grand_total: 90000000, currency: 'IDR' }));
        const dryRunResponsePromise = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                    `/api/bpa-rules/${created.data.ulid}/dry-run` &&
                response.request().method() === 'POST',
        );
        await dryRunDialog.getByTestId('bpa-dry-run-submit').click();
        expect((await dryRunResponsePromise).status()).toBe(200);
        await expect(
            dryRunDialog.getByText('Conditions matched', { exact: true }),
        ).toBeVisible();
        await expect(
            dryRunDialog.getByText(/In-app notification/).first(),
        ).toBeVisible();
        await expect(
            dryRunDialog.getByText(/Follow-up note/).first(),
        ).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(dryRunDialog).toBeHidden();

        await row.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const editDialog = page.getByTestId('bpa-rule-dialog');
        await expect(editDialog).toBeVisible();
        await expect(
            editDialog.getByRole('heading', {
                name: 'Edit BPA Rule',
                exact: true,
            }),
        ).toBeVisible();
        await expect(editDialog.locator('#bpa-rule-active')).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await editDialog.locator('#bpa-rule-active').click();
        await expect(editDialog.locator('#bpa-rule-active')).toHaveAttribute(
            'aria-checked',
            'false',
        );
        const updateResponsePromise = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                    `/api/bpa-rules/${created.data.ulid}` &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByTestId('bpa-rule-save').click();
        const updateResponse = await updateResponsePromise;
        expect(updateResponse.status()).toBe(200);
        const updated = (await updateResponse.json()) as {
            data: { is_active: boolean };
        };
        expect(updated.data.is_active).toBe(false);
        await expect(editDialog).toBeHidden();
        await expect(row.getByText('Inactive', { exact: true })).toBeVisible();

        await row.getByRole('button', { name: 'Actions' }).click();
        await page
            .getByRole('menuitem', { name: 'Delete', exact: true })
            .click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toBeVisible();
        await expect(
            confirm.getByText(
                `Delete rule "${CREATED_RULE_NAME}"? Execution history is removed with the rule.`,
                { exact: true },
            ),
        ).toBeVisible();
        const deleteResponsePromise = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                    `/api/bpa-rules/${created.data.ulid}` &&
                response.request().method() === 'DELETE',
        );
        await confirm
            .getByRole('button', { name: 'Delete', exact: true })
            .click();
        expect((await deleteResponsePromise).status()).toBe(204);
        await expect(confirm).toBeHidden();
        await expect(
            page.getByRole('row').filter({ hasText: CREATED_RULE_NAME }),
        ).toHaveCount(0);
    });
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`BPA rules mobile 390x844 (${scheme})`, () => {
        test.use({
            viewport: { width: 390, height: 844 },
            colorScheme: scheme,
        });

        test.beforeEach(async ({ page }) => {
            await preparePage(page);
        });

        test('renders cards and responsive dialog with zero clipped primary buttons', async ({
            page,
        }) => {
            const viewport = { width: 390, height: 844 };
            await openBpaRules(page);
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');

            await expect(page.getByTestId('mobile-card-list')).toBeVisible();
            const seededCard = page
                .getByTestId('mobile-card')
                .filter({ hasText: SEEDED_RULES[0].name });
            await expect(seededCard).toBeVisible();
            await expect(
                seededCard
                    .getByText(SEEDED_RULES[0].eventLabel, { exact: true })
                    .first(),
            ).toBeVisible();
            await expect(
                seededCard.getByTitle(SEEDED_RULES[0].event, { exact: true }),
            ).toBeVisible();
            await expect(
                seededCard.getByText(SEEDED_RULES[0].event, { exact: true }),
            ).toHaveCount(0);
            await expect(
                seededCard.getByText('Active', { exact: true }),
            ).toBeVisible();
            await expectNoHorizontalOverflow(page);

            const newRuleButton = page.getByRole('button', {
                name: 'New Rule',
                exact: true,
            });
            const refreshButton = page.getByRole('button', {
                name: 'Refresh',
                exact: true,
            });
            await expectUnclipped(newRuleButton, viewport);
            await expectUnclipped(refreshButton, viewport);

            await newRuleButton.click();
            const dialog = page.getByTestId('bpa-rule-dialog');
            await expect(dialog).toBeVisible();
            await expect(dialog).toHaveAttribute(
                'data-mobile-fullscreen',
                'true',
            );
            await expect(
                dialog.getByRole('heading', {
                    name: 'New BPA Rule',
                    exact: true,
                }),
            ).toBeVisible();

            const cancelButton = dialog.getByRole('button', {
                name: 'Cancel',
                exact: true,
            });
            const saveButton = dialog.getByTestId('bpa-rule-save');
            await expectUnclipped(cancelButton, viewport);
            await expectUnclipped(saveButton, viewport);
            await expectUnclipped(
                dialog.getByRole('button', {
                    name: 'Add condition',
                    exact: true,
                }),
                viewport,
            );
            await expectUnclipped(
                dialog.getByRole('button', { name: 'Add action', exact: true }),
                viewport,
            );
            await expectNoHorizontalOverflow(page);

            await cancelButton.click();
            await expect(dialog).toBeHidden();
        });
    });
}

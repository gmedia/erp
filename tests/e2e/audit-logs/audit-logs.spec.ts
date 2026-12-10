import { expect, test } from '@playwright/test';
import { APPLY_FILTERS_LABEL, login } from '../helpers';

test.describe('Audit Log', () => {
    test('audit log page lists recorded changes and filters by module', async ({
        page,
    }) => {
        await login(page, undefined, undefined, { requireDashboard: false });

        await page.goto('/audit-logs');
        await expect(page.locator('table')).toBeVisible();
        await expect(page.getByText('Loading...')).not.toBeVisible();

        const rows = page.locator('tbody tr');
        await expect(rows.first()).toBeVisible();

        await page.getByRole('button', { name: 'Filters' }).click();
        const filterDialog = page.getByRole('dialog', { name: 'Filters' });
        await filterDialog.getByRole('combobox').nth(0).click();
        await page
            .getByRole('option', { name: 'Journal Entry', exact: true })
            .click();
        await filterDialog
            .getByRole('button', { name: 'Apply Filters' })
            .click();

        await expect
            .poll(async () => {
                const texts = await rows.allTextContents();
                return (
                    texts.length > 0 &&
                    texts.every((text) => text.includes('Journal Entry'))
                );
            })
            .toBe(true);

        const moduleCells = await rows
            .locator('td:nth-child(3)')
            .allTextContents();
        expect(moduleCells.length).toBeGreaterThan(0);
        for (const text of moduleCells) {
            expect(text).not.toContain('App\\Models\\');
        }
    });

    test('journal update appears as Diubah with a localized summary and history', async ({
        page,
    }) => {
        await login(page, undefined, undefined, { requireDashboard: false });

        const token = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        expect(token).toBeTruthy();

        const api = page.context().request;
        const headers = {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        };

        const findAccountId = async (search: string): Promise<number> => {
            const response = await api.get(
                `/api/accounts?search=${encodeURIComponent(search)}&per_page=100`,
                { headers },
            );
            expect(response.ok()).toBeTruthy();
            const payload = (await response.json()) as
                | Array<{ id: number; name: string }>
                | { data?: Array<{ id: number; name: string }> };
            const rows = Array.isArray(payload)
                ? payload
                : (payload.data ?? []);
            const match =
                rows.find(
                    (account) =>
                        account.name.toLowerCase() === search.toLowerCase(),
                ) ?? rows[0];
            expect(match).toBeTruthy();

            return match.id;
        };

        const debitAccountId = await findAccountId('Cash in Banks');
        const creditAccountId = await findAccountId('Sales Revenue');
        expect(debitAccountId).not.toBe(creditAccountId);

        const stamp = Date.now();
        const oldDescription = `E2E Audit Lama ${stamp}`;
        const newDescription = `E2E Audit Baru ${stamp}`;
        const entryDate = new Date().toISOString().slice(0, 10);
        const lines = [
            { account_id: debitAccountId, debit: 1000, credit: 0 },
            { account_id: creditAccountId, debit: 0, credit: 1000 },
        ];

        const createResponse = await api.post('/api/journal-entries', {
            headers,
            data: {
                entry_date: entryDate,
                description: oldDescription,
                lines,
            },
        });
        expect(createResponse.status(), await createResponse.text()).toBe(201);
        const created = (await createResponse.json()) as {
            data?: { id?: number; ulid?: string };
        };
        const journalId = created.data?.id;
        const journalUlid = created.data?.ulid;
        expect(journalId).toBeTruthy();
        expect(journalUlid).toBeTruthy();

        const updateResponse = await api.put(
            `/api/journal-entries/${journalUlid}`,
            {
                headers,
                data: {
                    entry_date: entryDate,
                    description: newDescription,
                    lines,
                },
            },
        );
        expect(updateResponse.ok(), await updateResponse.text()).toBeTruthy();

        // Find a system-caused journal log through the API so the assertion
        // below targets a known row instead of relying on first-page ordering.
        const systemLogResponse = await api.get(
            '/api/audit-logs?subject_type=JournalEntry' +
                '&sort_by=causer_id&sort_direction=asc&per_page=100',
            { headers },
        );
        expect(systemLogResponse.ok()).toBeTruthy();
        const systemLogPayload = (await systemLogResponse.json()) as
            | Array<{ causer_name: string | null; subject_id: number | null }>
            | {
                  data?: Array<{
                      causer_name: string | null;
                      subject_id: number | null;
                  }>;
              };
        const systemLogs = Array.isArray(systemLogPayload)
            ? systemLogPayload
            : (systemLogPayload.data ?? []);
        const systemLog = systemLogs
            .filter(
                (log) => log.causer_name === null && log.subject_id !== null,
            )
            .sort(
                (left, right) =>
                    (right.subject_id ?? 0) - (left.subject_id ?? 0),
            )[0];
        expect(systemLog).toBeTruthy();
        const systemSubjectId = Number(systemLog?.subject_id ?? 0);
        expect(systemSubjectId).toBeGreaterThan(0);

        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await page.goto('/audit-logs');
        await expect(page.locator('table')).toBeVisible();
        await expect(page.locator('tbody tr').first()).toBeVisible();

        await page.getByRole('button', { name: 'Filter' }).click();
        const filterDialog = page.getByRole('dialog', { name: 'Filter' });
        await filterDialog.getByRole('combobox').nth(0).click();
        await page
            .getByRole('option', { name: 'Jurnal Umum', exact: true })
            .click();
        await filterDialog
            .getByRole('button', { name: 'Terapkan filter' })
            .click();

        const auditRow = page
            .locator('tbody tr')
            .filter({
                has: page.getByRole('cell', {
                    name: String(journalId),
                    exact: true,
                }),
            })
            .filter({ hasText: 'Diubah' })
            .first();
        await expect(auditRow).toBeVisible();
        await expect(auditRow).toContainText('Mengubah');
        await expect(auditRow).toContainText('deskripsi');
        await expect(auditRow).toContainText('Jurnal Umum');
        await expect(auditRow).not.toContainText('App\\Models\\');

        await page.getByRole('button', { name: 'Filter' }).click();
        const systemFilterDialog = page.getByRole('dialog', {
            name: 'Filter',
        });
        await systemFilterDialog
            .getByPlaceholder(/Cari ringkasan|Search summary/)
            .fill(String(systemSubjectId));
        await systemFilterDialog
            .getByRole('button', { name: 'Terapkan filter' })
            .click();

        const systemCauserRow = page
            .locator('tbody tr')
            .filter({
                has: page.getByRole('cell', {
                    name: String(systemSubjectId),
                    exact: true,
                }),
            })
            .filter({ hasText: 'Sistem' })
            .first();
        await expect(systemCauserRow).toBeVisible();
        await expect(
            systemCauserRow.getByRole('cell', {
                name: 'Sistem',
                exact: true,
            }),
        ).toBeVisible();

        await page.goto('/journal-entries');
        const searchInput = page.getByPlaceholder(/Cari jurnal/i).first();
        await expect(searchInput).toBeVisible();
        await searchInput.fill(newDescription);
        await searchInput.press('Enter');

        const journalRow = page
            .locator('tbody tr')
            .filter({ hasText: newDescription })
            .first();
        await expect(journalRow).toBeVisible();
        await journalRow.getByRole('button', { name: 'Aksi' }).first().click();
        // Row action labels are hardcoded English in ActionsDropdown.
        await page.getByRole('menuitem', { name: 'View' }).click();

        const viewDialog = page.getByRole('dialog', {
            name: 'Detail Jurnal Umum',
        });
        await expect(viewDialog).toBeVisible();
        await expect(viewDialog.getByText('Riwayat perubahan')).toBeVisible();
        await expect(viewDialog.getByText('Diubah').first()).toBeVisible({
            timeout: 15000,
        });
        await expect(
            viewDialog.getByText(oldDescription).first(),
        ).toBeVisible();
        await expect(
            viewDialog.getByText(newDescription).first(),
        ).toBeVisible();
    });
});

const MOBILE_VIEWPORTS = [
    { width: 360, height: 800 },
    { width: 390, height: 844 },
] as const;

const MODULE_LABELS = {
    en: 'Journal Entry',
    id: 'Jurnal Umum',
} as const;

for (const viewport of MOBILE_VIEWPORTS) {
    for (const locale of ['en', 'id'] as const) {
        test.describe(`Audit Log module label ${viewport.width}px ${locale}`, () => {
            test.use({ viewport, hasTouch: true });

            test(`shows ${MODULE_LABELS[locale]} on mobile cards and filter options`, async ({
                page,
            }) => {
                await page.addInitScript(
                    (value) => localStorage.setItem('app_locale', value),
                    locale,
                );
                await login(page, undefined, undefined, {
                    requireDashboard: false,
                });

                const listResponse = page.waitForResponse(
                    (response) =>
                        response.request().method() === 'GET' &&
                        new URL(response.url()).pathname === '/api/audit-logs',
                    { timeout: 20000 },
                );
                await page.goto('/audit-logs');
                await listResponse;

                await expect(
                    page.getByTestId('mobile-card').first(),
                ).toBeVisible({ timeout: 20000 });
                await expect(page.locator('table')).toHaveCount(0);

                await page.getByTestId('filter-button').click();
                const filterDialog = page.getByRole('dialog');
                await filterDialog.getByRole('combobox').nth(0).click();
                await page
                    .getByRole('option', {
                        name: MODULE_LABELS[locale],
                        exact: true,
                    })
                    .click();

                const filteredResponse = page.waitForResponse(
                    (response) =>
                        response.request().method() === 'GET' &&
                        new URL(response.url()).pathname ===
                            '/api/audit-logs' &&
                        new URL(response.url()).searchParams.get(
                            'subject_type',
                        ) === 'JournalEntry',
                    { timeout: 20000 },
                );
                await filterDialog
                    .getByRole('button', {
                        name: APPLY_FILTERS_LABEL[locale],
                    })
                    .click();
                await filteredResponse;

                const card = page.getByTestId('mobile-card').first();
                await expect(card).toBeVisible();
                await expect(card).toContainText(MODULE_LABELS[locale]);
                await expect(card).not.toContainText('App\\Models\\');
            });
        });
    }
}

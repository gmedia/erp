import { expect, test, type Locator, type Page } from '@playwright/test';
import { login, openModule } from '../helpers';

const ROUTE = '/companies';
const API = '/api/companies';

const MODE_LABELS = {
    off: 'Off (no budget check)',
    warn: 'Warn only (allow with warning)',
    block: 'Block (reject when over budget)',
} as const;

type BudgetControlMode = keyof typeof MODE_LABELS;

interface CompanyRow {
    id: number;
    ulid: string;
    code: string;
    name: string;
    is_default: boolean;
    budget_control_mode: BudgetControlMode;
}

function collectErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch'))
            return;
        if (text.includes('Download the React DevTools')) return;
        errors.push(`console: ${text}`);
    });
    return errors;
}

async function apiGet<T>(page: Page, path: string): Promise<T> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token, 'api_token must exist after login').toBeTruthy();
    const response = await page.request.get(path, {
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
    });
    if (!response.ok()) {
        throw new Error(
            `GET ${path} failed: ${response.status()} ${await response.text()}`,
        );
    }
    return (await response.json()) as T;
}

test.describe('Budget control mode', () => {
    test('renders the company budget control setting and switches it back to the original mode', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        let company: CompanyRow | undefined;
        let originalMode: BudgetControlMode | undefined;

        const openEditDialog = async (): Promise<Locator> => {
            const row = page
                .locator('tbody tr')
                .filter({ hasText: company!.code })
                .first();
            await expect(row).toBeVisible();
            await row.getByRole('button', { name: 'Actions' }).click();
            await page
                .getByRole('menuitem', { name: 'Edit', exact: true })
                .click();
            const dialog = page.getByRole('dialog', {
                name: 'Edit Company',
            });
            await expect(dialog).toBeVisible();
            return dialog;
        };

        const selectMode = async (
            dialog: Locator,
            mode: BudgetControlMode,
        ): Promise<void> => {
            const trigger = dialog.getByRole('combobox', {
                name: 'Budget control mode',
                exact: true,
            });
            await trigger.click();
            await page
                .getByRole('option', {
                    name: MODE_LABELS[mode],
                    exact: true,
                })
                .click();
            await expect(trigger).toContainText(MODE_LABELS[mode]);
        };

        const saveDialog = async (dialog: Locator): Promise<void> => {
            const saved = page.waitForResponse(
                (response) =>
                    response.request().method() === 'PUT' &&
                    new URL(response.url()).pathname ===
                        `${API}/${company!.ulid}`,
            );
            await dialog
                .getByRole('button', { name: 'Update', exact: true })
                .click();
            const response = await saved;
            expect(response.status()).toBe(200);
            await expect(dialog).toBeHidden();
        };

        const fetchCompany = async (): Promise<CompanyRow> => {
            const response = await apiGet<{ data: CompanyRow }>(
                page,
                `${API}/${company!.ulid}`,
            );
            return response.data;
        };

        try {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            await openModule(page, ROUTE, API);

            await expect(
                page.getByRole('heading', { name: 'Companies', level: 1 }),
            ).toBeVisible();

            const listed = await apiGet<{ data: CompanyRow[] }>(
                page,
                `${API}?per_page=100`,
            );
            company =
                listed.data.find((item) => item.is_default) ?? listed.data[0];
            expect(company, 'a company must exist').toBeTruthy();
            originalMode = company!.budget_control_mode;
            expect(MODE_LABELS[originalMode]).toBeTruthy();
            const targetMode: BudgetControlMode =
                originalMode === 'warn' ? 'block' : 'warn';

            const row = page
                .locator('tbody tr')
                .filter({ hasText: company!.code })
                .first();
            await expect(row).toBeVisible();

            const dialog = await openEditDialog();
            await expect(
                dialog.getByText(
                    'Checks active budgets when creating, updating, submitting, or approving purchase requests and purchase orders.',
                ),
            ).toBeVisible();
            await expect(
                dialog.getByRole('combobox', {
                    name: 'Budget control mode',
                    exact: true,
                }),
            ).toContainText(MODE_LABELS[originalMode]);
            await selectMode(dialog, targetMode);
            await saveDialog(dialog);
            expect((await fetchCompany()).budget_control_mode).toBe(targetMode);

            const restoreDialog = await openEditDialog();
            await expect(
                restoreDialog.getByRole('combobox', {
                    name: 'Budget control mode',
                    exact: true,
                }),
            ).toContainText(MODE_LABELS[targetMode]);
            await selectMode(restoreDialog, originalMode);
            await saveDialog(restoreDialog);
            expect((await fetchCompany()).budget_control_mode).toBe(
                originalMode,
            );

            expect(errors).toEqual([]);
        } finally {
            if (company && originalMode) {
                const token = await page.evaluate(() =>
                    localStorage.getItem('api_token'),
                );
                if (token) {
                    const response = await page.request.put(
                        `${API}/${company.ulid}`,
                        {
                            headers: {
                                Accept: 'application/json',
                                'Content-Type': 'application/json',
                                Authorization: `Bearer ${token}`,
                            },
                            data: { budget_control_mode: originalMode },
                        },
                    );
                    expect(response.ok(), await response.text()).toBeTruthy();
                }
            }
        }
    });
});

import { expect, test, type Page, type Response } from '@playwright/test';
import { apiGet, sendJson } from '../business-flows/helpers';
import { pickLeafAccounts, postJournalForReport } from '../fixtures/accounting';
import { expectResponseOk, login } from '../helpers';

interface AccountNode {
    code: string;
    balance: number;
    children?: AccountNode[];
}

interface Psak118Report {
    sections: { category: string; accounts: AccountNode[] }[];
}

const isReportRequest = (response: Response, presentation: string | null) => {
    const url = new URL(response.url());

    return (
        url.pathname === '/api/reports/income-statement' &&
        url.searchParams.get('presentation') === presentation &&
        response.request().method() === 'GET'
    );
};

const findNode = (
    nodes: AccountNode[],
    code: string,
): AccountNode | undefined =>
    nodes
        .flatMap((node) => [node, ...(node.children ?? [])])
        .find((node) => node.code === code);

/** Kategori yang memuat akun, beserta nilainya, dari respons laporan. */
async function placementOf(response: Response, code: string) {
    await expectResponseOk(response);
    const { report } = (await response.json()) as { report: Psak118Report };

    return report.sections.flatMap(({ category, accounts }) => {
        const node = findNode(accounts, code);

        return node ? [{ category, balance: node.balance }] : [];
    });
}

async function chooseInvestingCategory(page: Page, code: string) {
    await page.goto('/accounts');
    const search = page.getByPlaceholder('Search code or name...');
    await search.fill(code);
    const searched = page.waitForResponse(
        (r) =>
            r.url().includes('/api/accounts') &&
            r.url().includes(code) &&
            r.request().method() === 'GET',
    );
    await search.press('Enter');
    await expectResponseOk(await searched);

    const row = page
        .locator('div.group')
        .filter({ has: page.getByText(code, { exact: true }) });
    await row.hover();
    await row.getByRole('button', { name: 'Actions' }).click();
    await page.getByRole('menuitem', { name: 'Edit' }).click();

    const dialog = page.getByRole('dialog');
    const category = dialog.getByRole('combobox', {
        name: 'PSAK 118 Category',
    });
    await expect(category).toHaveText('Default');
    await category.click();
    await page.getByRole('option', { name: 'Investing', exact: true }).click();

    const saved = page.waitForResponse(
        (r) =>
            r.url().includes('/api/accounts/') &&
            r.request().method() === 'PUT',
    );
    await dialog.getByRole('button', { name: /Update|Save|Submit/i }).click();
    await expectResponseOk(await saved);
}

test('PSAK 118 presentation follows the account category and is exported', async ({
    page,
}) => {
    test.setTimeout(120000);
    await login(page, undefined, undefined, { requireDashboard: false });

    // Akun dan jurnal dibuat sendiri, jadi tidak bergantung pada nilai seed.
    const [cash] = await pickLeafAccounts(page, { type: 'asset' });
    const { data: activeAccounts } = await apiGet<{
        data: { coa_version_id: number }[];
    }>(page, '/api/accounts?type=asset&per_page=1');
    const code = `BB${Date.now()}`;
    const created = await sendJson(page, 'POST', '/api/accounts', {
        coa_version_id: activeAccounts[0].coa_version_id,
        code,
        name: 'Pendapatan Bunga Bank',
        type: 'revenue',
        normal_balance: 'credit',
        level: 1,
        is_active: true,
    });
    expect(created.status).toBe(201);
    const account = created.json.data as { id: number };
    const amount = 1234567;
    await postJournalForReport(page, {
        description: `Bunga bank ${code}`,
        lines: [
            { accountId: cash.id, debit: amount },
            { accountId: account.id, credit: amount },
        ],
    });

    const standard = page.waitForResponse((r) => isReportRequest(r, null));
    await page.goto('/reports/income-statement');
    await expectResponseOk(await standard);
    await expect(
        page.getByRole('tab', { name: 'Standard format' }),
    ).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByTestId('psak118-subtotal-net_profit')).toHaveCount(
        0,
    );

    const psak118 = page.waitForResponse((r) => isReportRequest(r, 'psak118'));
    await page.getByRole('tab', { name: 'PSAK 118' }).click();
    expect(await placementOf(await psak118, code)).toEqual([
        { category: 'operating', balance: amount },
    ]);
    await expect(page.getByText(code, { exact: true })).toBeVisible();
    await expect(
        page.getByTestId('psak118-subtotal-operating_profit'),
    ).toContainText('Operating Profit');
    await expect(
        page.getByTestId(
            'psak118-subtotal-profit_before_financing_and_income_tax',
        ),
    ).toContainText('Profit Before Financing and Income Taxes');

    await chooseInvestingCategory(page, code);

    const recategorised = page.waitForResponse((r) =>
        isReportRequest(r, 'psak118'),
    );
    await page.goto('/reports/income-statement?presentation=psak118');
    expect(await placementOf(await recategorised, code)).toEqual([
        { category: 'investing', balance: amount },
    ]);

    // Filter tetap bekerja tanpa mengubah format penyajian.
    const filtered = page.waitForResponse(
        (r) =>
            isReportRequest(r, 'psak118') &&
            r.url().includes('department_id=none'),
    );
    await page.getByRole('combobox', { name: 'Department' }).click();
    await page.getByRole('button', { name: 'Without Department' }).click();
    expect(await placementOf(await filtered, code)).toEqual([
        { category: 'investing', balance: amount },
    ]);

    const exported = page.waitForResponse(
        (r) =>
            r.url().includes('/api/reports/income-statement/export') &&
            r.request().method() === 'POST',
    );
    await page.getByRole('button', { name: /^Export$/i }).click();
    const exportResponse = await exported;
    await expectResponseOk(exportResponse);
    expect(exportResponse.request().postDataJSON()).toMatchObject({
        presentation: 'psak118',
        department_id: 'none',
    });
});

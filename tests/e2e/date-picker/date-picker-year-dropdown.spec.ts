import { expect, test, type Locator, type Page } from '@playwright/test';

import { openApAgingReport } from '../ap-aging-report/helpers';
import {
    expectResponseOk,
    openModule,
} from '../helpers';
import {
    createJournalEntry,
    searchJournalEntry,
} from '../journal-entries/helpers';

const TARGET_YEAR = new Date().getFullYear() - 5;
const TARGET_DATE = `${TARGET_YEAR}-01-15`;
const TARGET_DATE_TYPED = `15/01/${TARGET_YEAR}`;
const TARGET_DATE_REPORT = `${TARGET_YEAR}-01-15`;
const TARGET_DATE_REPORT_DROPDOWN = `${TARGET_YEAR}-01-20`;
const createdEntryIds: number[] = [];

async function ensureFiscalYearForTargetDate(page: Page): Promise<void> {
    const token = await page.evaluate(() =>
        localStorage.getItem('api_token'),
    );
    const response = await page.request.post('/api/fiscal-years', {
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
        data: {
            name: `E2E FY ${TARGET_YEAR} ${Date.now()}`,
            start_date: `${TARGET_YEAR}-01-01`,
            end_date: `${TARGET_YEAR}-12-31`,
            status: 'open',
        },
    });

    expect(response.status()).toBeLessThan(400);
}

async function openJournalEntryEditDialog(page: Page): Promise<Locator> {
    const reference = await createJournalEntry(page);
    await searchJournalEntry(page, reference);

    const row = page
        .locator('tbody tr')
        .filter({ hasText: reference })
        .first();
    await expect(row).toBeVisible();

    await row.getByRole('button', { name: 'Actions' }).first().click();
    await page.getByRole('menuitem', { name: 'Edit' }).click();

    const dialog = page.getByRole('dialog', { name: /Edit/i }).first();
    await expect(dialog).toBeVisible();

    return dialog;
}

async function expectNoOpenDropdown(page: Page): Promise<void> {
    await expect(page.locator('[data-slot="select-content"]')).toHaveCount(0);
    await expect(page.getByRole('listbox')).toHaveCount(0);
}

async function pickYearAndMonth(
    page: Page,
    calendar: Locator,
    year: string,
    monthLabel: string,
): Promise<void> {
    await calendar
        .getByRole('combobox', { name: 'Choose the Year' })
        .click();

    const yearOption = page.getByRole('option', { name: year, exact: true });
    await expect(yearOption).toBeVisible();
    // The dropdown range starts at 1990 (issue #648 lower bound).
    await expect(
        page.getByRole('option', { name: '1990', exact: true }),
    ).toHaveCount(1);
    await yearOption.click();
    await expectNoOpenDropdown(page);

    await calendar
        .getByRole('combobox', { name: 'Choose the Month' })
        .click();
    const monthOption = page.getByRole('option', {
        name: monthLabel,
        exact: true,
    });
    await expect(monthOption).toBeVisible();
    await monthOption.click();
    await expectNoOpenDropdown(page);
}

async function deleteJournalEntry(page: Page, id: number): Promise<void> {
    const token = await page.evaluate(() =>
        localStorage.getItem('api_token'),
    );
    const response = await page.request.delete(`/api/journal-entries/${id}`, {
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
    });

    expect(response.status()).toBeLessThan(400);
}

async function submitJournalEntryEdit(
    page: Page,
    dialog: Locator,
): Promise<{ id?: number; entry_date?: string }> {
    const updateRequestPromise = page.waitForRequest(
        (request) =>
            request.url().includes('/api/journal-entries/') &&
            ['PUT', 'PATCH'].includes(request.method()),
    );
    const updateResponsePromise = page.waitForResponse(
        (response) =>
            response.url().includes('/api/journal-entries/') &&
            ['PUT', 'PATCH'].includes(response.request().method()),
    );

    await dialog
        .locator('form')
        .first()
        .locator('button[type="submit"]')
        .click();

    const updateRequest = await updateRequestPromise;
    const updateResponse = await updateResponsePromise;
    await expectResponseOk(updateResponse);
    await expect(dialog).not.toBeVisible();

    const payload = updateRequest.postDataJSON() as { entry_date?: string };
    const body = (await updateResponse.json()) as {
        data?: { id?: number };
        id?: number;
    };

    const id = body.data?.id ?? body.id;

    if (id !== undefined) {
        createdEntryIds.push(id);
    }

    return { id, entry_date: payload.entry_date };
}

test.afterEach(async ({ page }) => {
    while (createdEntryIds.length > 0) {
        const id = createdEntryIds.pop();

        if (id !== undefined) {
            await deleteJournalEntry(page, id);
        }
    }
});

test.describe('Date picker year dropdown and typed date', () => {
    test.beforeEach(async ({ page }) => {
        await openModule(page, '/journal-entries', '/api/journal-entries');
        await ensureFiscalYearForTargetDate(page);
    });

    test('can pick a date five years ago from the month and year dropdown', async ({
        page,
    }) => {
        const dialog = await openJournalEntryEditDialog(page);
        const trigger = dialog.getByRole('button', {
            name: 'Date',
            exact: true,
        });
        await expect(trigger).toBeVisible();
        await trigger.click();

        const calendar = page
            .locator('[data-slot="popover-content"][data-state="open"]')
            .filter({ has: page.locator('[data-slot="calendar"]') });
        await expect(calendar).toBeVisible();

        await pickYearAndMonth(page, calendar, String(TARGET_YEAR), 'Jan');

        const dayButton = calendar.locator(
            `button[data-date="${TARGET_DATE}"]`,
        );
        await expect(dayButton).toBeVisible();
        await dayButton.click();
        await expect(dayButton).toHaveAttribute(
            'data-selected-single',
            'true',
        );

        await page.keyboard.press('Escape');
        await expect(calendar).not.toBeVisible();

        const input = dialog.getByRole('textbox', {
            name: 'Date',
            exact: true,
        });
        await expect(input).toHaveValue(TARGET_DATE_TYPED);

        const payload = await submitJournalEntryEdit(page, dialog);
        expect(payload.entry_date).toBe(TARGET_DATE);
    });

    test('can type a regional date and reject an invalid date', async ({
        page,
    }) => {
        const dialog = await openJournalEntryEditDialog(page);
        const input = dialog.getByRole('textbox', {
            name: 'Date',
            exact: true,
        });
        await expect(input).toBeVisible();

        await input.fill('31/02/2021');
        await input.press('Tab');
        await expect(
            dialog.getByText('Please enter a valid date.'),
        ).toBeVisible();

        await input.fill(TARGET_DATE_TYPED);
        await input.press('Tab');
        await expect(input).toHaveValue(TARGET_DATE_TYPED);
        await expect(
            dialog.getByText('Please enter a valid date.'),
        ).toHaveCount(0);

        const payload = await submitJournalEntryEdit(page, dialog);
        expect(payload.entry_date).toBe(TARGET_DATE);
    });
});

test.describe('Report date filter year dropdown and typed date', () => {
    test('can type and pick a date five years ago in the report filter', async ({
        page,
    }) => {
        await openApAgingReport(page);

        await page.getByTestId('filter-button').click();
        const typedDialog = page.getByRole('dialog').first();
        await expect(typedDialog).toBeVisible();

        const typedField = typedDialog
            .getByText('As of Date', { exact: true })
            .locator('..');
        const typedInput = typedField.locator('input');
        await typedInput.fill(TARGET_DATE_TYPED);
        await typedInput.press('Tab');
        await expect(typedInput).toHaveValue(TARGET_DATE_TYPED);

        const typedRequestPromise = page.waitForRequest(
            (request) =>
                request.method() === 'GET' &&
                request.url().includes('/api/reports/ap-aging') &&
                !request.url().includes('/export') &&
                new URL(request.url()).searchParams.get('as_of_date') ===
                    TARGET_DATE_REPORT,
        );
        await typedDialog
            .getByRole('button', { name: 'Apply Filters' })
            .click();
        await typedRequestPromise;
        await expect(typedDialog).not.toBeVisible();

        await page.getByTestId('filter-button').click();
        const dropdownDialog = page.getByRole('dialog').first();
        await expect(dropdownDialog).toBeVisible();

        const dropdownField = dropdownDialog
            .getByText('As of Date', { exact: true })
            .locator('..');
        await dropdownField.locator('button').click();

        const calendar = page
            .locator('[data-slot="popover-content"][data-state="open"]')
            .filter({ has: page.locator('[data-slot="calendar"]') });
        await expect(calendar).toBeVisible();

        await pickYearAndMonth(page, calendar, String(TARGET_YEAR), 'Jan');

        const dayButton = calendar.locator(
            `button[data-date="${TARGET_DATE_REPORT_DROPDOWN}"]`,
        );
        await expect(dayButton).toBeVisible();
        await dayButton.click();
        await page.keyboard.press('Escape');
        await expect(calendar).not.toBeVisible();

        const dropdownRequestPromise = page.waitForRequest(
            (request) =>
                request.method() === 'GET' &&
                request.url().includes('/api/reports/ap-aging') &&
                !request.url().includes('/export') &&
                new URL(request.url()).searchParams.get('as_of_date') ===
                    TARGET_DATE_REPORT_DROPDOWN,
        );
        await dropdownDialog
            .getByRole('button', { name: 'Apply Filters' })
            .click();
        await dropdownRequestPromise;
    });
});

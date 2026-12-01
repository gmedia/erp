import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const LOCALE_KEY = 'app_locale';

type Locale = 'id' | 'en';

async function useLocale(page: Page, locale: Locale): Promise<void> {
    await page.addInitScript(
        ([key, value]) => localStorage.setItem(key, value),
        [LOCALE_KEY, locale],
    );
}

const expectations = {
    id: {
        breadcrumb: 'Departemen',
        entityType: 'Jenis Entitas',
        approvableType: 'Jenis yang Disetujui',
    },
    en: {
        breadcrumb: 'Departments',
        entityType: 'Entity Type',
        approvableType: 'Approvable Type',
    },
} as const;

for (const locale of ['id', 'en'] as const) {
    const expected = expectations[locale];

    test.describe(`issue 728 desktop i18n (${locale})`, () => {
        test.beforeEach(async ({ page }) => {
            await useLocale(page, locale);
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test('department breadcrumb uses the page title translation', async ({
            page,
        }) => {
            const response = page.waitForResponse(
                (candidate) =>
                    candidate.url().includes('/api/departments') &&
                    candidate.request().method() === 'GET',
            );
            await page.goto('/departments');
            await expectResponseOk(await response);
            await expect(page).toHaveURL(/\/departments$/);

            const breadcrumb = page.getByRole('navigation', {
                name: 'breadcrumb',
            });
            await expect(breadcrumb).toContainText(expected.breadcrumb);
            await expect(breadcrumb).not.toContainText(
                locale === 'id' ? 'Departments' : 'Departemen',
            );
        });

        test('pipeline audit trail translates the entity type column', async ({
            page,
        }) => {
            const response = page.waitForResponse(
                (candidate) =>
                    candidate.url().includes('/api/pipeline-audit-trail') &&
                    candidate.request().method() === 'GET',
            );
            await page.goto('/pipeline-audit-trail');
            await expectResponseOk(await response);
            await expect(page).toHaveURL(/\/pipeline-audit-trail$/);
            await expect(
                page.getByRole('columnheader', {
                    name: expected.entityType,
                }),
            ).toBeVisible();
        });

        test('approval flows translates the approvable type column', async ({
            page,
        }) => {
            const response = page.waitForResponse(
                (candidate) =>
                    candidate.url().includes('/api/approval-flows') &&
                    candidate.request().method() === 'GET',
            );
            await page.goto('/approval-flows');
            await expectResponseOk(await response);
            await expect(page).toHaveURL(/\/approval-flows$/);
            await expect(
                page.getByRole('columnheader', {
                    name: expected.approvableType,
                }),
            ).toBeVisible();
        });
    });
}

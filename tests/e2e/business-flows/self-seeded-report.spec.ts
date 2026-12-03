import { expect, test } from '@playwright/test';

import { pickLeafAccounts, postJournalForReport } from '../fixtures/accounting';
import { login } from '../helpers';
import { getFiscalYearId, readReportTotals } from './helpers';

/**
 * Contoh spec yang menyiapkan datanya sendiri (issue #845).
 *
 * - Akun acuan dipilih dari COA (`/api/accounts?postable=1`), bukan dari laporan.
 * - Jurnal dibuat lewat API dengan nominal unik, lalu saldo laporan dibandingkan
 *   sebagai delta. Tidak ada asumsi nilai seed, tidak ada urutan antar test.
 */
test.describe('Laporan: data mandiri (self-seeded)', () => {
    test.setTimeout(180000);

    test('jurnal yang diposting via API menggeser total aset sebesar nominalnya', async ({
        page,
    }) => {
        await login(page, undefined, undefined, { requireDashboard: false });

        const [asset] = await pickLeafAccounts(page, { type: 'asset' });
        const [revenue] = await pickLeafAccounts(page, { type: 'revenue' });
        const fiscalYearId = await getFiscalYearId(page);
        const before = await readReportTotals(page, fiscalYearId);

        // Nominal unik agar jurnal lain tidak ikut terhitung di dalam delta.
        const amount = 987650 + (Date.now() % 1000);
        const description = `E2E SELF ${Date.now()}`;

        const journal = await postJournalForReport(page, {
            description,
            lines: [
                { accountId: asset.id, debit: amount },
                { accountId: revenue.id, credit: amount },
            ],
        });
        expect(journal.status).toBe('posted');

        const after = await readReportTotals(page, fiscalYearId);

        expect(after.assets - before.assets).toBe(amount);
        expect(after.revenue - before.revenue).toBe(amount);
        expect(after.trialDebit - before.trialDebit).toBe(amount);
        expect(after.trialCredit - before.trialCredit).toBe(amount);
    });
});

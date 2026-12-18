import { Page, expect } from '@playwright/test';
import { apiGet, sendJson, toNumber } from '../business-flows/helpers';

/**
 * Data mandiri untuk spec akuntansi (issue #845).
 *
 * Aturan:
 * - Akun acuan diambil dari daftar COA (`GET /api/accounts`), BUKAN dari respons
 *   laporan yang sedang diuji (hindari ketergantungan melingkar, lihat #114).
 * - Jurnal disiapkan lewat API, bukan UI.
 * - Tidak bergantung pada seed spesifik: setiap pemanggil membuat data sendiri.
 */

export type AccountType =
    'asset' | 'liability' | 'equity' | 'revenue' | 'expense';

export interface LeafAccount {
    id: number;
    code: string;
    name: string;
    type: AccountType;
}

interface AccountRow {
    id: number;
    code: string;
    name: string;
    type: AccountType;
    normal_balance?: 'debit' | 'credit';
    is_active?: boolean;
}

/**
 * Saldo normal yang lazim per tipe akun. Akun kontra (mis. `12510 Accumulated
 * Depreciation - ROU Asset`: `type: 'asset'`, `normal_balance: 'credit'`)
 * berlawanan dengan nilai ini dan harus dilewati: debit/kredit di sana
 * menggeser total laporan ke arah terbalik (#1727).
 */
const EXPECTED_NORMAL_BALANCE: Record<AccountType, 'debit' | 'credit'> = {
    asset: 'debit',
    expense: 'debit',
    liability: 'credit',
    equity: 'credit',
    revenue: 'credit',
};

/**
 * Ambil akun daun (postable) aktif dengan tipe tertentu dari COA aktif,
 * urut kode naik, tanpa akun kontra (saldo normal berlawanan dengan tipenya).
 * Gagal dengan pesan jelas bila COA tidak memiliki akun yang dibutuhkan.
 */
export async function pickLeafAccounts(
    page: Page,
    options: { type: AccountType; count?: number },
): Promise<LeafAccount[]> {
    const count = options.count ?? 1;
    const expectedNormalBalance = EXPECTED_NORMAL_BALANCE[options.type];
    // Tanpa `sort_by` urutannya `created_at DESC` (bergantung urutan seeder).
    // Arah urutan `/api/accounts` dibaca dari `sort_order`, bukan
    // `sort_direction` (lihat `IndexAccountRequest`); default-nya `desc`.
    const body = await apiGet<{ data?: AccountRow[] }>(
        page,
        `/api/accounts?postable=1&type=${options.type}&is_active=1&sort_by=code&sort_order=asc&per_page=100`,
    );
    const rows = (body.data ?? []).filter(
        (row) =>
            row.type === options.type &&
            row.is_active !== false &&
            (!row.normal_balance ||
                row.normal_balance === expectedNormalBalance),
    );
    expect(
        rows.length,
        `COA aktif harus memiliki minimal ${count} akun ${options.type} daun`,
    ).toBeGreaterThanOrEqual(count);

    return rows.slice(0, count).map((row) => ({
        id: Number(row.id),
        code: row.code,
        name: row.name,
        type: row.type,
    }));
}

export interface PostJournalLine {
    accountId: number;
    debit?: number;
    credit?: number;
    departmentId?: number | null;
    memo?: string;
}

export interface PostJournalOptions {
    lines: PostJournalLine[];
    description: string;
    entryDate?: string;
}

export interface PostedJournal {
    id: number;
    status: 'posted';
}

/**
 * Buat jurnal (draft) lalu posting lewat API. Alur ini sama dengan UI:
 * `POST /api/journal-entries` (draft; field `status` di body diabaikan backend)
 * lalu `POST /api/posting-journals/post` dengan `{ ids }`.
 * Debit harus sama dengan kredit, dan baris departemen hanya untuk akun
 * pendapatan/beban (#563).
 */
export async function postJournalForReport(
    page: Page,
    options: PostJournalOptions,
): Promise<PostedJournal> {
    const entryDate =
        options.entryDate ?? new Date().toISOString().slice(0, 10);
    const created = await sendJson(page, 'POST', '/api/journal-entries', {
        entry_date: entryDate,
        description: options.description,
        lines: options.lines.map((line) => ({
            account_id: line.accountId,
            debit: line.debit ?? 0,
            credit: line.credit ?? 0,
            department_id: line.departmentId ?? null,
            memo: line.memo ?? null,
        })),
    });
    expect(created.status, 'POST /api/journal-entries harus 2xx').toBeLessThan(
        300,
    );

    const data = (created.json.data ?? created.json) as Record<string, unknown>;
    const id = toNumber(data.id);
    expect(id, 'jurnal baru harus memiliki id').toBeGreaterThan(0);

    const posted = await sendJson(page, 'POST', '/api/posting-journals/post', {
        ids: [id],
    });
    expect(
        posted.status,
        'POST /api/posting-journals/post harus 2xx',
    ).toBeLessThan(300);
    const failures = (posted.json.failures ?? {}) as Record<string, string>;
    expect(
        Object.keys(failures),
        `jurnal ${id} harus berhasil diposting`,
    ).toHaveLength(0);

    return { id, status: 'posted' };
}

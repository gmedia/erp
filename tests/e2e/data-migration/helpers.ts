import { expect, type APIResponse, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { resolveArtisanRunner } from '../php-runner';

const UPLOAD_PURPOSE = 'migration_cutover_spreadsheet';

/** Penanda unik per proses E2E agar nomor dokumen dan email tidak bentrok antar run. */
export const RUN_ID = Date.now().toString(36);

export const ULID_PATTERN = /[0-9a-hjkmnp-tv-z]{26}/i;

export interface Branch {
    id: number;
    ulid: string;
    name: string;
}

export interface StagedBatch {
    ulid: string;
    name: string;
    status: string;
}

type Method = 'get' | 'post';

async function apiRequest(
    page: Page,
    method: Method,
    path: string,
    options: Record<string, unknown> = {},
): Promise<APIResponse> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));

    if (!token) {
        throw new Error('api_token missing from browser localStorage');
    }

    const headers = {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
    };
    const request = page.context().request;

    return method === 'get'
        ? request.get(path, { ...options, headers })
        : request.post(path, { ...options, headers });
}

export async function apiJson<T>(
    page: Page,
    method: Method,
    path: string,
    data?: Record<string, unknown>,
    expectedStatuses: number[] = [200, 201],
): Promise<T> {
    const response = await apiRequest(page, method, path, data ? { data } : {});
    expect(
        expectedStatuses,
        `${method.toUpperCase()} ${path} -> ${response.status()} ${await response.text()}`,
    ).toContain(response.status());

    return ((await response.json()) as { data: T }).data;
}

export async function pickBranches(page: Page): Promise<[Branch, Branch]> {
    const branches = await apiJson<Branch[]>(
        page,
        'get',
        '/api/branches?per_page=50',
    );
    expect(branches.length).toBeGreaterThanOrEqual(2);

    return [branches[0], branches[1]];
}

/** Tanggal mulai tahun fiskal terbuka paling awal: periode yang pasti boleh menerima saldo awal. */
export async function openingDate(page: Page): Promise<string> {
    const years = await apiJson<Array<{ status: string; start_date: string }>>(
        page,
        'get',
        '/api/fiscal-years?per_page=100',
    );
    const open = years
        .filter((year) => year.status === 'open')
        .map((year) => String(year.start_date).slice(0, 10))
        .sort();

    expect(
        open.length,
        'butuh minimal satu tahun fiskal terbuka',
    ).toBeGreaterThan(0);

    return open[0];
}

export function shiftDate(date: string, days: number): string {
    const shifted = new Date(`${date}T00:00:00Z`);
    shifted.setUTCDate(shifted.getUTCDate() + days);

    return shifted.toISOString().slice(0, 10);
}

export function csv(
    headers: string[],
    rows: Array<Array<string | number>>,
): string {
    return `${[headers, ...rows].map((row) => row.map(String).join(',')).join('\n')}\n`;
}

export async function uploadSpreadsheet(
    page: Page,
    filename: string,
    contents: string,
): Promise<string> {
    const bytes = Buffer.from(contents, 'utf-8');
    const init = await apiRequest(page, 'post', '/api/uploads', {
        data: {
            purpose: UPLOAD_PURPOSE,
            file_name: filename,
            file_size: bytes.length,
        },
    });
    expect(init.status()).toBe(201);
    const uploadId = ((await init.json()) as { data: { upload_id: string } })
        .data.upload_id;

    const chunk = await page
        .context()
        .request.put(`/api/uploads/${uploadId}/chunks/0`, {
            headers: await authHeaders(page),
            multipart: {
                chunk: { name: filename, mimeType: 'text/csv', buffer: bytes },
            },
        });
    expect(chunk.ok()).toBeTruthy();

    const complete = await apiRequest(
        page,
        'post',
        `/api/uploads/${uploadId}/complete`,
    );
    expect(complete.ok()).toBeTruthy();

    return uploadId;
}

async function authHeaders(page: Page): Promise<Record<string, string>> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));

    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

export async function createStagedBatch(
    page: Page,
    spec: { name: string; entity: string; contents: string },
): Promise<StagedBatch> {
    const uploadId = await uploadSpreadsheet(
        page,
        `${spec.entity}-${RUN_ID}.csv`,
        spec.contents,
    );
    const created = await apiJson<StagedBatch>(
        page,
        'post',
        '/api/data-migration/batches',
        {
            name: spec.name,
            source_system: 'excel_standard',
            entity_type: spec.entity,
            upload_id: uploadId,
        },
    );

    return apiJson<StagedBatch>(
        page,
        'post',
        `/api/data-migration/batches/${created.ulid}/stage`,
        {},
    );
}

export interface FinancialSet {
    gl: StagedBatch;
    ar: StagedBatch;
    ap: StagedBatch;
}

/**
 * Tiga batch finansial dua cabang yang saling cocok (Dr = Cr per cabang, saldo piutang/utang buku besar
 * sama dengan subledger) sehingga 39900 bernilai 0,00 di setiap cabang. `tied: false` membuat piutang
 * cabang pertama selisih Rp5.000.000 dari buku besar agar gerbang menahan commit.
 */
export async function createFinancialSet(
    page: Page,
    tag: string,
    options: { tied: boolean },
): Promise<FinancialSet> {
    const [first, second] = await pickBranches(page);
    const date = await openingDate(page);
    const a = String(first.id);
    const b = String(second.id);
    const glRows = (
        branch: string,
        cash: number,
        receivable: number,
        payable: number,
        equity: number,
    ) => [
        ['11110', 'Kas dan Bank', cash, 0, branch, 'IDR', date],
        ['11200', 'Piutang Usaha', receivable, 0, branch, 'IDR', date],
        ['21100', 'Utang Usaha', 0, payable, branch, 'IDR', date],
        ['31000', 'Modal dan Saldo Laba', 0, equity, branch, 'IDR', date],
    ];
    const invoiceDate = shiftDate(date, -20);
    const dueDate = shiftDate(invoiceDate, 30);
    const document = (
        number: string,
        code: string,
        party: string,
        amount: number,
        branch: string,
    ) => [
        number,
        code,
        party,
        invoiceDate,
        dueDate,
        amount,
        amount,
        'IDR',
        1,
        branch,
    ];
    const receivableA = options.tied
        ? [35000000, 25000000]
        : [30000000, 25000000];

    const gl = await createStagedBatch(page, {
        name: `Saldo awal buku besar ${tag}`,
        entity: 'gl_opening_balances',
        contents: csv(
            [
                'account_code',
                'account_name',
                'debit',
                'credit',
                'branch_code',
                'currency_code',
                'opening_date',
            ],
            [
                ...glRows(a, 100000000, 60000000, 40000000, 120000000),
                ...glRows(b, 50000000, 30000000, 20000000, 60000000),
            ],
        ),
    });
    const ar = await createStagedBatch(page, {
        name: `Piutang usaha terbuka ${tag}`,
        entity: 'open_ar_invoices',
        contents: csv(
            [
                'invoice_number',
                'customer_code',
                'customer_name',
                'invoice_date',
                'due_date',
                'total_amount',
                'outstanding_amount',
                'currency_code',
                'exchange_rate',
                'branch_code',
            ],
            [
                document(
                    `SI.${tag}.A1`,
                    `PLG-${tag}-1`,
                    'PT Karya Sentosa Abadi',
                    receivableA[0],
                    a,
                ),
                document(
                    `SI.${tag}.A2`,
                    `PLG-${tag}-2`,
                    'CV Mitra Tani Makmur',
                    receivableA[1],
                    a,
                ),
                document(
                    `SI.${tag}.B1`,
                    `PLG-${tag}-3`,
                    'PT Cahaya Logistik Nusantara',
                    30000000,
                    b,
                ),
            ],
        ),
    });
    const ap = await createStagedBatch(page, {
        name: `Utang usaha terbuka ${tag}`,
        entity: 'open_ap_bills',
        contents: csv(
            [
                'bill_number',
                'supplier_code',
                'supplier_name',
                'bill_date',
                'due_date',
                'total_amount',
                'outstanding_amount',
                'currency_code',
                'exchange_rate',
                'branch_code',
            ],
            [
                document(
                    `PI.${tag}.A1`,
                    `PMS-${tag}-1`,
                    'PT Baja Mandiri Perkasa',
                    40000000,
                    a,
                ),
                document(
                    `PI.${tag}.B1`,
                    `PMS-${tag}-2`,
                    'CV Kemasan Prima Jaya',
                    20000000,
                    b,
                ),
            ],
        ),
    });

    return { gl, ar, ap };
}

export async function createCustomerBatch(
    page: Page,
    tag: string,
): Promise<StagedBatch> {
    const [first] = await pickBranches(page);

    return createStagedBatch(page, {
        name: `Master pelanggan ${tag}`,
        entity: 'customers',
        contents: csv(
            [
                'customer_code',
                'name',
                'email',
                'branch_code',
                'credit_limit',
                'is_active',
            ],
            [
                [
                    `PLG-${tag}-01`,
                    'PT Anugerah Boga Pratama',
                    `anugerah.${tag}@example.com`,
                    first.id,
                    75000000,
                    1,
                ],
                [
                    `PLG-${tag}-02`,
                    'CV Lintas Niaga Mandiri',
                    `lintasniaga.${tag}@example.com`,
                    first.id,
                    40000000,
                    1,
                ],
            ],
        ),
    });
}

/** Menjalankan antrean `database` sampai kosong: commit cutover berjalan di latar belakang. */
export function drainQueue(): void {
    const runner = resolveArtisanRunner();

    execFileSync(
        runner.command,
        [
            ...runner.baseArgs,
            'queue:work',
            '--stop-when-empty',
            '--max-time=90',
            '--quiet',
        ],
        { stdio: 'inherit' },
    );
}

export async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const sizes = await page.evaluate(() => ({
        scroll: document.documentElement.scrollWidth,
        inner: window.innerWidth,
    }));

    expect(
        sizes.scroll,
        `scrollWidth ${sizes.scroll} > innerWidth ${sizes.inner}`,
    ).toBeLessThanOrEqual(sizes.inner);
}

export function luminance(rgb: [number, number, number]): number {
    const [r, g, b] = rgb.map((channel) => {
        const value = channel / 255;

        return value <= 0.03928
            ? value / 12.92
            : ((value + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function contrastRatio(
    a: [number, number, number],
    b: [number, number, number],
): number {
    const [la, lb] = [luminance(a), luminance(b)];

    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

/** Warna teks dan latar efektif (leluhur terdekat yang tidak transparan), dinormalisasi ke rgb lewat canvas. */
export async function textAndBackground(
    page: Page,
    testId: string,
): Promise<{
    text: [number, number, number];
    background: [number, number, number];
}> {
    return page
        .getByTestId(testId)
        .first()
        .evaluate((element) => {
            const toRgb = (value: string): [number, number, number] => {
                const context = document
                    .createElement('canvas')
                    .getContext('2d');

                if (!context) {
                    return [0, 0, 0];
                }

                context.canvas.width = 1;
                context.canvas.height = 1;
                context.fillStyle = value;
                context.fillRect(0, 0, 1, 1);
                const [r, g, b] = context.getImageData(0, 0, 1, 1).data;

                return [r, g, b];
            };
            let node: Element | null = element;
            let background = 'rgb(255, 255, 255)';

            while (node) {
                const value = getComputedStyle(node).backgroundColor;

                if (!/rgba\(0,\s*0,\s*0,\s*0\)|transparent/.test(value)) {
                    background = value;
                    break;
                }

                node = node.parentElement;
            }

            return {
                text: toRgb(getComputedStyle(element).color),
                background: toRgb(background),
            };
        });
}

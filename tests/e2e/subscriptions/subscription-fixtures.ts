import { expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { resolveArtisanRunner } from '../php-runner';

/**
 * Fixture bersama E2E Langganan: token admin, produk/pelanggan/cabang dari API (tanpa nama statis),
 * serta pembuat paket & langganan dengan kode unik per pemanggilan. URL API memakai `ulid` (Rule 10).
 */

const TOKEN_KEY = 'api_token';

/** Kode paket yang dibuat spec pada worker ini; dipakai `cleanupSubscriptionData` untuk menghapus turunannya. */
const trackedPlanCodes = new Set<string>();

/** Daftarkan kode paket yang dibuat lewat UI agar ikut dibersihkan walau test gagal di tengah jalan. */
export function trackPlanCode(code: string): void {
    trackedPlanCodes.add(code);
}

export interface PlanItem {
    id: number;
    ulid: string;
    code: string | null;
    name: string;
}

export interface SubscriptionItem {
    id: number;
    ulid: string;
    subscription_number: string;
    status: string;
    subscription_plan_id: number;
    unit_price: string | null;
    plan: { id: number; name: string } | null;
}

export interface Fixtures {
    token: string;
    productId: number;
    productName: string;
    customerId: number;
    customerName: string;
    branchId: number;
    branchName: string;
}

/** Tanggal lokal `YYYY-MM-DD` (bukan UTC): sama dengan default tanggal UI. */
export function localDateString(date: Date = new Date()): string {
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${date.getFullYear()}-${month}-${day}`;
}

export function bearer(token: string) {
    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

export function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

export async function adminToken(
    page: Page,
    path = '/subscriptions',
): Promise<string> {
    await page.goto(path);
    const token = await page.evaluate(
        (key) => localStorage.getItem(key),
        TOKEN_KEY,
    );
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();
    return token as string;
}

async function firstRef(
    page: Page,
    headers: ReturnType<typeof bearer>,
    path: string,
): Promise<{ id: number }> {
    const response = await page.request.get(`${path}?per_page=1`, { headers });
    expect(response.ok(), await response.text()).toBeTruthy();
    const row = ((await response.json()) as { data: { id: number }[] }).data[0];
    expect(row, `${path} harus punya data seed`).toBeTruthy();
    return row;
}

export async function loadFixtures(
    page: Page,
    path = '/subscriptions',
): Promise<Fixtures> {
    const token = await adminToken(page, path);
    const headers = bearer(token);

    // Produk khusus per pemanggilan tanpa `ProductPrice`: resolver harga langganan memprioritaskan daftar harga
    // produk di atas `price` paket, sehingga produk seed (yang bisa berisi harga demo) membuat nominal tidak deterministik.
    const suffix = uniqueSuffix();
    const category = await firstRef(page, headers, '/api/product-categories');
    const unit = await firstRef(page, headers, '/api/units');
    const created = await page.request.post('/api/products', {
        headers,
        data: {
            code: `E2E-SUB-${suffix}`,
            name: `Produk Langganan E2E ${suffix}`,
            type: 'service',
            product_category_id: category.id,
            unit_id: unit.id,
            cost: '0',
            selling_price: '0',
            billing_model: 'subscription',
            status: 'active',
        },
    });
    expect(created.status(), await created.text()).toBe(201);
    const product = (
        (await created.json()) as {
            data: { id: number; name: string };
        }
    ).data;

    // Resource pelanggan tidak mengekspos cabang: telusuri cabang, pakai filter `branch_id` backend.
    const branches = await page.request.get('/api/branches?per_page=100', {
        headers,
    });
    expect(branches.ok()).toBeTruthy();
    const branchRows = (
        (await branches.json()) as { data: { id: number; name: string }[] }
    ).data;

    let branch: { id: number; name: string } | undefined;
    let customer: { id: number; name: string } | undefined;
    for (const candidate of branchRows) {
        const response = await page.request.get(
            `/api/customers?per_page=1&branch_id=${candidate.id}`,
            { headers },
        );
        expect(response.ok()).toBeTruthy();
        const found = (
            (await response.json()) as { data: { id: number; name: string }[] }
        ).data[0];
        if (found) {
            branch = candidate;
            customer = found;
            break;
        }
    }
    expect(customer, 'pelanggan ber-cabang harus ada').toBeTruthy();

    return {
        token,
        productId: product.id,
        productName: product.name,
        customerId: customer!.id,
        customerName: customer!.name,
        branchId: branch!.id,
        branchName: branch!.name,
    };
}

export async function createPlan(
    page: Page,
    fx: Fixtures,
    overrides: Partial<{ name: string; price: string; code: string }> = {},
): Promise<PlanItem> {
    const suffix = uniqueSuffix();
    const response = await page.request.post('/api/subscription-plans', {
        headers: bearer(fx.token),
        data: {
            product_id: fx.productId,
            name: overrides.name ?? `Paket E2E ${suffix}`,
            code: overrides.code ?? `E2E-${suffix}`,
            billing_interval: 'monthly',
            price: overrides.price ?? '100000.00',
            trial_days: 0,
            is_proratable: true,
            is_active: true,
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    const plan = ((await response.json()) as { data: PlanItem }).data;
    trackPlanCode(plan.code ?? overrides.code ?? `E2E-${suffix}`);
    return plan;
}

export async function createSubscription(
    page: Page,
    fx: Fixtures,
    plan: PlanItem,
    startDate: string = localDateString(),
): Promise<SubscriptionItem> {
    const response = await page.request.post('/api/subscriptions', {
        headers: bearer(fx.token),
        data: {
            branch_id: fx.branchId,
            customer_id: fx.customerId,
            subscription_plan_id: plan.id,
            quantity: '1',
            start_date: startDate,
            status: 'draft',
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: SubscriptionItem }).data;
}

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 },
    );
}

/**
 * Hapus semua data E2E turunan paket yang dilacak (`createPlan` / `trackPlanCode`): jadwal pengakuan,
 * catatan penagihan, langganan, faktur (+ jurnal, faktur pajak, baris pajak, state pipeline, log aktivitas),
 * lalu paketnya. Dijalankan langsung ke DB per kode paket (bukan lewat UI/API) sehingga tetap andal saat test
 * gagal; idempoten dan hanya menyentuh kode yang dilacak worker ini. Dipanggil dari `afterEach`.
 */
export function cleanupSubscriptionData(): void {
    if (trackedPlanCodes.size === 0) {
        return;
    }

    const codes = JSON.stringify([...trackedPlanCodes]);
    const php = [
        `$codes = json_decode('${codes}', true);`,
        `$planIds = \\App\\Models\\SubscriptionPlan::whereIn('code', $codes)->pluck('id');`,
        `$subIds = \\App\\Models\\CustomerSubscription::whereIn('subscription_plan_id', $planIds)->pluck('id');`,
        `$recordIds = \\App\\Models\\SubscriptionBillingRecord::whereIn('customer_subscription_id', $subIds)->pluck('id');`,
        `$invoiceIds = \\App\\Models\\SubscriptionBillingRecord::whereIn('id', $recordIds)->whereNotNull('customer_invoice_id')->pluck('customer_invoice_id');`,
        `$invoiceType = (new \\App\\Models\\CustomerInvoice())->getMorphClass();`,
        `$schedules = \\App\\Models\\SubscriptionRevenueSchedule::whereIn('customer_subscription_id', $subIds);`,
        `$journalIds = $schedules->pluck('journal_entry_id')`,
        `    ->merge(\\App\\Models\\CustomerInvoice::whereIn('id', $invoiceIds)->pluck('journal_entry_id'))`,
        `    ->merge(\\App\\Models\\JournalEntry::where('source_type', $invoiceType)->whereIn('source_id', $invoiceIds)->pluck('id'))`,
        `    ->merge(\\App\\Models\\TaxInvoice::where('source_type', $invoiceType)->whereIn('source_id', $invoiceIds)->pluck('journal_entry_id'))`,
        `    ->filter()->unique()->values();`,
        `\\App\\Models\\SubscriptionRevenueSchedule::whereIn('customer_subscription_id', $subIds)->delete();`,
        `\\App\\Models\\SubscriptionBillingRecord::whereIn('id', $recordIds)->delete();`,
        `\\App\\Models\\CustomerSubscription::whereIn('id', $subIds)->delete();`,
        `\\App\\Models\\TaxInvoice::where('source_type', $invoiceType)->whereIn('source_id', $invoiceIds)->update(['replaced_tax_invoice_id' => null]);`,
        `\\App\\Models\\TaxInvoice::where('source_type', $invoiceType)->whereIn('source_id', $invoiceIds)->delete();`,
        `\\App\\Models\\TaxDocumentLine::where('taxable_type', $invoiceType)->whereIn('taxable_id', $invoiceIds)->delete();`,
        `\\App\\Models\\PipelineEntityState::where('entity_type', $invoiceType)->whereIn('entity_id', $invoiceIds)->delete();`,
        `\\App\\Models\\CustomerInvoice::whereIn('id', $invoiceIds)->delete();`,
        `\\App\\Models\\JournalEntryLine::whereIn('journal_entry_id', $journalIds)->delete();`,
        `\\App\\Models\\JournalEntry::whereIn('id', $journalIds)->delete();`,
        `\\Illuminate\\Support\\Facades\\DB::table('activity_log')->where(fn ($q) => $q->where('subject_type', $invoiceType)->whereIn('subject_id', $invoiceIds))`,
        `    ->orWhere(fn ($q) => $q->where('subject_type', \\App\\Models\\CustomerSubscription::class)->whereIn('subject_id', $subIds))`,
        `    ->orWhere(fn ($q) => $q->where('subject_type', \\App\\Models\\SubscriptionBillingRecord::class)->whereIn('subject_id', $recordIds))`,
        `    ->orWhere(fn ($q) => $q->where('subject_type', \\App\\Models\\SubscriptionPlan::class)->whereIn('subject_id', $planIds))->delete();`,
        `\\App\\Models\\SubscriptionPlan::whereIn('id', $planIds)->delete();`,
        // Produk per-test (`E2E-SUB-*`) dibuat `loadFixtures`; hapus yang sudah tak dipakai paket mana pun, abaikan bila masih terpakai.
        `\\App\\Models\\Product::where('code', 'like', 'E2E-SUB-%')->get()->each(function ($product) {`,
        `    try {`,
        `        if (! \\App\\Models\\SubscriptionPlan::where('product_id', $product->id)->exists()) {`,
        `            $product->delete();`,
        `        }`,
        `    } catch (\\Throwable $e) {`,
        `        // Produk masih direferensikan data lain: biarkan.`,
        `    }`,
        `});`,
        `echo "SUBSCRIPTION_E2E_CLEANED\\n";`,
    ].join('\n');

    const output = runTinker(php);

    // PsySH menelan exception dan tetap exit 0, jadi sukses harus dibuktikan lewat penanda.
    if (!output.includes('SUBSCRIPTION_E2E_CLEANED')) {
        throw new Error(
            `Subscription E2E cleanup failed. Output: ${output.slice(0, 800)}`,
        );
    }

    trackedPlanCodes.clear();
}

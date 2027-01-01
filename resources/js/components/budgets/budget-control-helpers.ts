export type BudgetControlMode = 'off' | 'warn' | 'block';

export interface BudgetCommitmentWarning {
    scope: 'account' | 'company_period';
    budget_ids: number[];
    period_start: string | null;
    period_end: string | null;
    branch_id: number | null;
    department_id: number | null;
    account_id: number | null;
    account_code: string | null;
    account_name: string | null;
    budget_amount: string;
    actual_spent: string;
    open_commitments: string;
    candidate_amount: string;
    projected_total: string;
    remaining_amount: string;
    exceeded_amount: string;
    exceeded: boolean;
    message?: string;
}

export interface BudgetCommitmentSummary {
    scope: 'account' | 'company_period';
    budget_ids: number[];
    period_start: string | null;
    period_end: string | null;
    branch_id: number | null;
    department_id: number | null;
    account_id: number | null;
    account_code: string | null;
    account_name: string | null;
    budget_amount: string;
    actual_spent: string;
    open_commitments: string;
    candidate_amount: string;
    projected_total: string;
    remaining_amount: string;
    exceeded_amount: string;
    exceeded: boolean;
}

export interface BudgetCommitmentCheckResult {
    mode: BudgetControlMode;
    exceeded: boolean;
    warnings: BudgetCommitmentWarning[];
    summary: BudgetCommitmentSummary | null;
}

export interface BudgetCheckLineInput {
    account_id?: number | null;
    purchase_request_item_id?: number | null;
    quantity?: number | null;
    amount: number;
}

/** Extract structured `budget_warnings` safely from any API JSON response. */
export function extractBudgetWarnings(
    response: unknown,
): BudgetCommitmentWarning[] {
    if (typeof response !== 'object' || response === null) {
        return [];
    }

    const raw = (response as { budget_warnings?: unknown }).budget_warnings;

    if (!Array.isArray(raw)) {
        return [];
    }

    return raw.filter(
        (entry): entry is BudgetCommitmentWarning =>
            typeof entry === 'object' &&
            entry !== null &&
            typeof (entry as { budget_amount?: unknown }).budget_amount ===
                'string' &&
            typeof (entry as { exceeded_amount?: unknown }).exceeded_amount ===
                'string',
    );
}

/** Format warning toast copy when backend returns non-blocking budget warnings. */
export function formatBudgetWarningToast(
    warnings: readonly BudgetCommitmentWarning[],
    fallbackTitle = 'Budget limit exceeded',
): string | null {
    if (warnings.length === 0) {
        return null;
    }

    const messages = warnings
        .map((warning) => warning.message?.trim())
        .filter((msg): msg is string => Boolean(msg));

    if (messages.length > 0) {
        return messages.join(' ');
    }

    return fallbackTitle;
}

/** Build candidate lines for a Purchase Request draft check. */
export function buildPurchaseRequestBudgetLines(
    items: ReadonlyArray<{
        quantity?: number | string | null;
        estimated_unit_price?: number | string | null;
    }>,
    estimatedAmount?: number | string | null,
): BudgetCheckLineInput[] {
    const lines: BudgetCheckLineInput[] = [];

    for (const item of items) {
        const qty = Number(item.quantity ?? 0);
        const unitPrice = Number(item.estimated_unit_price ?? 0);
        const amount =
            Number.isFinite(qty) && Number.isFinite(unitPrice)
                ? Math.max(0, qty * unitPrice)
                : 0;

        if (amount > 0) {
            lines.push({ amount: Number(amount.toFixed(2)) });
        }
    }

    if (lines.length === 0) {
        const fallback = Number(estimatedAmount ?? 0);

        if (Number.isFinite(fallback) && fallback > 0) {
            lines.push({ amount: Number(fallback.toFixed(2)) });
        }
    }

    return lines;
}

/** Build candidate lines for a Purchase Order draft check, preserving PR linkage to avoid double-counting. */
export function buildPurchaseOrderBudgetLines(
    items: ReadonlyArray<{
        purchase_request_item_id?: string | number | null;
        quantity?: number | string | null;
        unit_price?: number | string | null;
        discount_percent?: number | string | null;
        tax_percent?: number | string | null;
    }>,
): BudgetCheckLineInput[] {
    const lines: BudgetCheckLineInput[] = [];

    for (const item of items) {
        const qty = Number(item.quantity ?? 0);
        const price = Number(item.unit_price ?? 0);
        const discount = Number(item.discount_percent ?? 0);
        const tax = Number(item.tax_percent ?? 0);

        if (!Number.isFinite(qty) || qty <= 0 || !Number.isFinite(price)) {
            continue;
        }

        const base = qty * price;
        const discounted =
            base * (1 - (Number.isFinite(discount) ? discount : 0) / 100);
        const amount = Math.max(
            0,
            discounted * (1 + (Number.isFinite(tax) ? tax : 0) / 100),
        );

        const rawPrItemId = item.purchase_request_item_id;
        const parsedPrItemId =
            rawPrItemId !== null &&
            rawPrItemId !== undefined &&
            String(rawPrItemId).trim() !== '' &&
            Number.isInteger(Number(rawPrItemId)) &&
            Number(rawPrItemId) > 0
                ? Number(rawPrItemId)
                : null;

        lines.push({
            purchase_request_item_id: parsedPrItemId,
            quantity: qty,
            amount: Number(amount.toFixed(2)),
        });
    }

    return lines;
}

/** Parse a backend string decimal amount safely to number for UI formatting only. */
export function parseDecimalForDisplay(
    value: string | number | null | undefined,
): number {
    const parsed = Number(value ?? 0);

    return Number.isFinite(parsed) ? parsed : 0;
}

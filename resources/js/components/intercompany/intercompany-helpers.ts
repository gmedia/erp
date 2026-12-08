import type { TranslatableLabel } from '@/components/common/TranslatedText';

export const INTERCOMPANY_TX_ENDPOINT = '/api/intercompany-transactions';
export const INTERCOMPANY_RULE_ENDPOINT = '/api/intercompany-elimination-rules';
export const INTERCOMPANY_TX_QUERY_KEY = ['intercompany-transactions'];
export const INTERCOMPANY_RULE_QUERY_KEY = ['intercompany-elimination-rules'];

export const INTERCOMPANY_STATUSES = [
    'draft',
    'pending_approval',
    'approved',
    'posted',
    'reversed',
    'cancelled',
] as const;
export type IntercompanyStatus = (typeof INTERCOMPANY_STATUSES)[number];

export const INTERCOMPANY_TYPES = [
    'sale',
    'recharge',
    'loan',
    'transfer',
] as const;
export type IntercompanyType = (typeof INTERCOMPANY_TYPES)[number];

/** Jenis yang wajib menyertakan akun lawan di kedua entitas (selaras `COUNTERPART_REQUIRED_TYPES`). */
export const COUNTERPART_REQUIRED_TYPES: readonly string[] = [
    'loan',
    'transfer',
];

export const INTERCOMPANY_RULE_TYPES = [
    'receivable_payable',
    'revenue_expense',
    'unrealized_profit',
    'investment_equity',
] as const;
export type IntercompanyRuleType = (typeof INTERCOMPANY_RULE_TYPES)[number];

export interface CompanyRef {
    id: number;
    ulid: string;
    code: string;
    name: string;
}

export interface AccountRef {
    id: number;
    code: string;
    name: string;
}

export interface JournalRef {
    id: number;
    entry_number: string;
}

export interface IntercompanyTransactionItem {
    id: number;
    ulid: string;
    transaction_number: string;
    status: IntercompanyStatus;
    transaction_type: IntercompanyType;
    transaction_date: string;
    amount: string;
    currency_id: number;
    currency: { id: number; code: string; name: string };
    source_company_id: number;
    target_company_id: number;
    source_company: CompanyRef;
    target_company: CompanyRef;
    source_counterpart_account_id: number | null;
    target_counterpart_account_id: number | null;
    source_counterpart_account: AccountRef | null;
    target_counterpart_account: AccountRef | null;
    description: string | null;
    reference: string | null;
    source_journal_entry: JournalRef | null;
    target_journal_entry: JournalRef | null;
    source_reversal_journal_entry?: JournalRef | null;
    target_reversal_journal_entry?: JournalRef | null;
    reversal_reason: string | null;
}

export interface IntercompanyRuleItem {
    id: number;
    ulid: string;
    name: string;
    rule_type: IntercompanyRuleType;
    source_account_code: string;
    target_account_code: string;
    is_active: boolean;
    notes: string | null;
}

export interface ReconciliationComparison {
    variance: string;
    status: 'matched' | 'mismatch';
}

export interface ReconciliationPair {
    source_company: CompanyRef | null;
    target_company: CompanyRef | null;
    transactions_count: number;
    receivable_payable: ReconciliationComparison & {
        receivable_account_code: string;
        payable_account_code: string;
        receivable_balance: string;
        payable_balance: string;
    };
    revenue_expense: ReconciliationComparison & {
        revenue_account_code: string;
        expense_account_code: string;
        revenue_balance: string;
        expense_balance: string;
    };
    status: 'matched' | 'mismatch';
}

export interface ReconciliationResult {
    as_of_date: string;
    date_from: string | null;
    pairs: ReconciliationPair[];
    totals: { pairs_count: number; mismatch_count: number };
}

export type IntercompanyWorkflowAction =
    | 'submit'
    | 'approve'
    | 'post'
    | 'cancel';

/** Izin `intercompany_transaction.*` pemakai yang membatasi aksi mutasi di UI. */
export interface IntercompanyPermissions {
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
    canApprove: boolean;
    canPost: boolean;
    canReverse: boolean;
    /**
     * Form transaksi memuat dropdown perusahaan (`company`), mata uang (`currency`), dan akun (`account`); tanpa
     * keduanya tombol Tambah/Ubah disembunyikan agar tidak memicu 403.
     */
    canLookup: boolean;
}

/** Aksi tersedia = status dokumen mengizinkan DAN pemakai punya izin (server tetap memvalidasi). */
export function resolveIntercompanyActions(
    item: IntercompanyTransactionItem,
    permissions: IntercompanyPermissions,
) {
    const isDraft = item.status === 'draft';
    const cancellable =
        isDraft ||
        item.status === 'pending_approval' ||
        item.status === 'approved';

    return {
        edit: permissions.canEdit && permissions.canLookup && isDraft,
        delete: permissions.canDelete && isDraft,
        submit: permissions.canCreate && isDraft,
        approve: permissions.canApprove && item.status === 'pending_approval',
        post: permissions.canPost && item.status === 'approved',
        reverse: permissions.canReverse && item.status === 'posted',
        cancel: permissions.canEdit && cancellable,
    };
}

/** Tautan jurnal cermin ke daftar jurnal (Rule 10: nomor jurnal, bukan id/ulid). */
export function journalSearchUrl(entryNumber: string): string {
    return `/journal-entries?search=${encodeURIComponent(entryNumber)}`;
}

export function companyLabel(company: CompanyRef | null): string {
    return company ? company.name : '-';
}

export const INTERCOMPANY_STATUS_OPTIONS = INTERCOMPANY_STATUSES.map(
    (value) => ({
        value,
        label: {
            key: `page.intercompany.status.${value}`,
            fallback: value,
        } satisfies TranslatableLabel,
    }),
);

export const INTERCOMPANY_TYPE_OPTIONS = INTERCOMPANY_TYPES.map((value) => ({
    value,
    label: {
        key: `page.intercompany.type.${value}`,
        fallback: value,
    } satisfies TranslatableLabel,
}));

export const INTERCOMPANY_RULE_TYPE_OPTIONS = INTERCOMPANY_RULE_TYPES.map(
    (value) => ({
        value,
        label: {
            key: `page.intercompany.rule_type.${value}`,
            fallback: value,
        } satisfies TranslatableLabel,
    }),
);

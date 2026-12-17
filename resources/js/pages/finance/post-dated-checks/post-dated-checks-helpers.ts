import type { FinanceDirection } from '@/components/finance/useEligibleDocuments';

export const POST_DATED_CHECK_ENDPOINT = '/api/post-dated-checks';
export const POST_DATED_CHECK_QUERY_KEY = ['post-dated-checks'];

export const POST_DATED_CHECK_STATUSES = [
    'received',
    'deposited',
    'cleared',
    'bounced',
] as const;

export type PostDatedCheckStatus = (typeof POST_DATED_CHECK_STATUSES)[number];

export interface PostDatedCheckAllocation {
    id: number;
    customer_invoice_id: number | null;
    supplier_bill_id: number | null;
    document_type: 'customer_invoice' | 'supplier_bill' | null;
    document_ulid: string | null;
    document_number: string | null;
    allocated_amount: string;
    allocated_base_amount: string;
}

export interface PostDatedCheckJournalLink {
    id: number;
    stage: string;
    book_code: string;
    journal_entry_id: number;
    entry_number: string | null;
    entry_date: string | null;
    entry_status: string | null;
}

export interface PostDatedCheck {
    id: number;
    ulid: string;
    document_number: string;
    company_id: number;
    branch_id: number;
    direction: FinanceDirection;
    check_number: string;
    issuer_bank_name: string;
    bank_account_id: number | null;
    customer_id: number | null;
    supplier_id: number | null;
    issue_date: string;
    maturity_date: string;
    deposited_at: string | null;
    cleared_date: string | null;
    bounced_date: string | null;
    bounce_reason: string | null;
    currency_code: string;
    exchange_rate: string;
    amount: string;
    base_amount: string;
    status: PostDatedCheckStatus;
    notes: string | null;
    created_by: number | null;
    company: { id: number; name: string } | null;
    branch: { id: number; name: string } | null;
    customer: { id: number; name: string } | null;
    supplier: { id: number; name: string } | null;
    bank_account: {
        id: number;
        ulid: string;
        code: string;
        name: string;
        is_cash_flow: boolean;
    } | null;
    allocations: PostDatedCheckAllocation[];
    journals: PostDatedCheckJournalLink[];
    created_at: string | null;
    updated_at: string | null;
}

export function postDatedCheckCounterparty(item: PostDatedCheck): string {
    return item.customer?.name ?? item.supplier?.name ?? '-';
}

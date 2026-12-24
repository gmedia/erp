import type { DocumentAttachment } from './document-attachment';

export interface JournalEntryLine {
    id?: number;
    account_id: number;
    account_name?: string;
    account_code?: string;
    debit: number;
    credit: number;
    memo?: string;
    branch_id?: string;
    branch_name?: string;
    department_id?: string | number | null;
    department_name?: string | null;
}

export interface JournalEntryLink {
    id: number;
    ulid: string;
    entry_number: string;
    entry_date: string;
}

export interface JournalEntry extends DocumentAttachment {
    id: number;
    ulid: string;
    entry_number: string;
    entry_date: string;
    reference?: string;
    description: string;
    fiscal_year_id: number;
    fiscal_year: {
        id: number;
        name: string;
    };
    status: 'draft' | 'posted' | 'void';
    lines: JournalEntryLine[];
    total_debit: number;
    total_credit: number;
    created_by: {
        id: number;
        name: string;
    };
    created_at: string;
    updated_at: string;
    can_be_reversed?: boolean;
    reversed_by?: JournalEntryLink | null;
    reverses?: JournalEntryLink | null;
}

export interface JournalEntryFormData {
    entry_date: string;
    reference: string;
    description: string;
    lines: JournalEntryLine[];
}

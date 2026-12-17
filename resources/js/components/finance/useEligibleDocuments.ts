import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';

export type FinanceDirection = 'receivable' | 'payable';

export const FINANCE_DIRECTIONS: readonly FinanceDirection[] = [
    'receivable',
    'payable',
];

export interface EligibleDocument {
    id: number;
    number: string;
    date: string | null;
    due_date: string | null;
    amount_due: string;
    currency: string;
    exchange_rate: string;
    status: string;
}

interface RawDocument {
    id: number;
    invoice_number?: string | null;
    bill_number?: string | null;
    invoice_date?: string | null;
    bill_date?: string | null;
    due_date?: string | null;
    amount_due?: string | number | null;
    currency?: string | null;
    exchange_rate?: string | number | null;
    status?: string | null;
}

interface PaginatedDocuments {
    data?: RawDocument[];
}

const RECEIVABLE_STATUSES = ['sent', 'partially_paid', 'overdue'];
const PAYABLE_STATUSES = ['confirmed', 'partially_paid', 'overdue'];

export function useEligibleDocuments(
    direction: FinanceDirection,
    counterpartyId: string,
    currency?: string,
) {
    const endpoint =
        direction === 'receivable'
            ? '/api/customer-invoices'
            : '/api/supplier-bills';
    const counterpartyParam =
        direction === 'receivable' ? 'customer_id' : 'supplier_id';
    const statuses =
        direction === 'receivable' ? RECEIVABLE_STATUSES : PAYABLE_STATUSES;

    return useQuery<EligibleDocument[]>({
        queryKey: [
            'finance-eligible-documents',
            direction,
            counterpartyId,
            currency ?? '',
        ],
        enabled: counterpartyId !== '',
        queryFn: async () => {
            const responses = await Promise.all(
                statuses.map((status) =>
                    axios.get<PaginatedDocuments>(endpoint, {
                        params: {
                            [counterpartyParam]: counterpartyId,
                            status,
                            per_page: 100,
                        },
                    }),
                ),
            );

            const unique = new Map<number, RawDocument>();

            for (const response of responses) {
                for (const row of response.data?.data ?? []) {
                    unique.set(row.id, row);
                }
            }

            const normalizedCurrency = currency?.toUpperCase();

            return [...unique.values()]
                .filter((row) => Number(row.amount_due ?? 0) > 0)
                .filter((row) => {
                    if (!normalizedCurrency) {
                        return true;
                    }

                    return (
                        String(row.currency ?? 'IDR').toUpperCase() ===
                        normalizedCurrency
                    );
                })
                .map((row) => ({
                    id: row.id,
                    number:
                        direction === 'receivable'
                            ? (row.invoice_number ?? `#${row.id}`)
                            : (row.bill_number ?? `#${row.id}`),
                    date:
                        (direction === 'receivable'
                            ? row.invoice_date
                            : row.bill_date) ?? null,
                    due_date: row.due_date ?? null,
                    amount_due: String(row.amount_due ?? '0'),
                    currency: String(row.currency ?? 'IDR').toUpperCase(),
                    exchange_rate: String(row.exchange_rate ?? '1'),
                    status: String(row.status ?? ''),
                }))
                .sort((a, b) => a.number.localeCompare(b.number));
        },
    });
}

'use client';

import {
    FinanceAmountCell,
    FinanceCounterpartyCell,
    FinanceDateCell,
    financeActionsColumn,
    financeColumn,
    financeColumnLabel,
} from '@/components/finance/finance-columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import {
    PostDatedCheckDirectionBadge,
    PostDatedCheckStatusBadge,
} from './PostDatedCheckBadges';
import {
    postDatedCheckCounterparty,
    type PostDatedCheck,
} from './post-dated-checks-helpers';

const label = (key: string, fallback: string) =>
    financeColumnLabel('page.post_dated_checks', key, fallback);

export function createPostDatedCheckColumns(): ColumnDef<PostDatedCheck>[] {
    const columns: ColumnDef<PostDatedCheck>[] = [
        financeColumn<PostDatedCheck>({
            id: 'document_number',
            label: label('document_number', 'Document No.'),
            accessorKey: 'document_number',
            mobile: 'title',
            identity: true,
            cell: (item) => (
                <div
                    className="max-w-56 truncate font-medium text-foreground"
                    title={item.document_number}
                >
                    {item.document_number}
                </div>
            ),
        }),
        financeColumn<PostDatedCheck>({
            id: 'counterparty',
            label: label('counterparty', 'Counterparty'),
            accessorFn: postDatedCheckCounterparty,
            mobile: 'subtitle',
            cell: (item) => (
                <FinanceCounterpartyCell
                    name={postDatedCheckCounterparty(item)}
                    branchName={item.branch?.name}
                    className="max-w-36"
                />
            ),
        }),
        financeColumn<PostDatedCheck>({
            id: 'direction',
            label: label('direction', 'Direction'),
            accessorKey: 'direction',
            mobile: 'badge',
            cell: (item) => (
                <PostDatedCheckDirectionBadge direction={item.direction} />
            ),
        }),
        financeColumn<PostDatedCheck>({
            id: 'check_number',
            label: label('check_number', 'Check / Bilyet No.'),
            accessorKey: 'check_number',
            mobile: 'detail',
            cell: (item) => (
                <div className="max-w-44 min-w-0">
                    <div className="truncate font-medium">
                        {item.check_number}
                    </div>
                    <div className="truncate text-xs text-muted-foreground md:hidden">
                        {item.issuer_bank_name}
                    </div>
                </div>
            ),
        }),
        financeColumn<PostDatedCheck>({
            id: 'issuer_bank',
            label: label('issuer_bank', 'Issuer Bank'),
            accessorKey: 'issuer_bank_name',
            mobile: 'hidden',
            cell: (item) => (
                <span
                    className="block max-w-28 truncate"
                    title={item.issuer_bank_name}
                >
                    {item.issuer_bank_name}
                </span>
            ),
        }),
        financeColumn<PostDatedCheck>({
            id: 'issue_date',
            label: label('issue_date', 'Issue Date'),
            accessorKey: 'issue_date',
            mobile: 'detail',
            cell: (item) => <FinanceDateCell value={item.issue_date} />,
        }),
        financeColumn<PostDatedCheck>({
            id: 'maturity_date',
            label: label('maturity_date', 'Maturity Date'),
            accessorKey: 'maturity_date',
            mobile: 'detail',
            cell: (item) => <FinanceDateCell value={item.maturity_date} />,
        }),
        financeColumn<PostDatedCheck>({
            id: 'amount',
            label: label('amount', 'Amount'),
            accessorKey: 'amount',
            mobile: 'amount',
            numeric: true,
            cell: (item) => (
                <FinanceAmountCell>
                    {formatCurrencyByRegionalSettings(item.amount, {
                        locale: FORMAT_LOCALE,
                        currency: item.currency_code,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    })}
                </FinanceAmountCell>
            ),
        }),
        financeColumn<PostDatedCheck>({
            id: 'status',
            label: label('status', 'Status'),
            accessorKey: 'status',
            mobile: 'badge',
            cell: (item) => <PostDatedCheckStatusBadge status={item.status} />,
        }),
        financeActionsColumn<PostDatedCheck>(),
    ];

    return columns.map((column) => ({
        ...column,
        meta: { ...(column.meta ?? {}), compact: true },
    }));
}

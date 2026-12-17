'use client';

import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { FORMAT_LOCALE, formatDate } from '@/utils/formatters';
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

const label = (key: string, fallback: string): TranslatableLabel => ({
    key,
    fallback,
});

export function createPostDatedCheckColumns(): ColumnDef<PostDatedCheck>[] {
    const documentNumberLabel = label(
        'page.post_dated_checks.column.document_number',
        'Document No.',
    );
    const counterpartyLabel = label(
        'page.post_dated_checks.column.counterparty',
        'Counterparty',
    );
    const directionLabel = label(
        'page.post_dated_checks.column.direction',
        'Direction',
    );
    const checkNumberLabel = label(
        'page.post_dated_checks.column.check_number',
        'Check / Bilyet No.',
    );
    const issuerBankLabel = label(
        'page.post_dated_checks.column.issuer_bank',
        'Issuer Bank',
    );
    const issueDateLabel = label(
        'page.post_dated_checks.column.issue_date',
        'Issue Date',
    );
    const maturityDateLabel = label(
        'page.post_dated_checks.column.maturity_date',
        'Maturity Date',
    );
    const amountLabel = label('page.post_dated_checks.column.amount', 'Amount');
    const statusLabel = label('page.post_dated_checks.column.status', 'Status');

    return [
        {
            id: 'document_number',
            accessorKey: 'document_number',
            header: () => <LabelText label={documentNumberLabel} />,
            meta: {
                headerLabel: documentNumberLabel,
                mobileLabel: documentNumberLabel,
                mobile: 'title',
                identity: true,
            },
            cell: ({ row }) => (
                <div
                    className="max-w-56 truncate font-medium text-foreground"
                    title={row.original.document_number}
                >
                    {row.original.document_number}
                </div>
            ),
        },
        {
            id: 'counterparty',
            accessorFn: (row) => postDatedCheckCounterparty(row),
            header: () => <LabelText label={counterpartyLabel} />,
            meta: {
                headerLabel: counterpartyLabel,
                mobileLabel: counterpartyLabel,
                mobile: 'subtitle',
            },
            cell: ({ row }) => (
                <span className="flex max-w-56 min-w-0 flex-col max-md:max-w-none">
                    <span className="truncate">
                        {postDatedCheckCounterparty(row.original)}
                    </span>
                    {row.original.branch?.name ? (
                        <span className="truncate text-xs text-muted-foreground">
                            {row.original.branch.name}
                        </span>
                    ) : null}
                </span>
            ),
        },
        {
            id: 'direction',
            accessorKey: 'direction',
            header: () => <LabelText label={directionLabel} />,
            meta: {
                headerLabel: directionLabel,
                mobileLabel: directionLabel,
                mobile: 'badge',
            },
            cell: ({ row }) => (
                <PostDatedCheckDirectionBadge
                    direction={row.original.direction}
                />
            ),
        },
        {
            id: 'check_number',
            accessorKey: 'check_number',
            header: () => <LabelText label={checkNumberLabel} />,
            meta: {
                headerLabel: checkNumberLabel,
                mobileLabel: checkNumberLabel,
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <div className="max-w-44 min-w-0">
                    <div className="truncate font-medium">
                        {row.original.check_number}
                    </div>
                    <div className="truncate text-xs text-muted-foreground md:hidden">
                        {row.original.issuer_bank_name}
                    </div>
                </div>
            ),
        },
        {
            id: 'issuer_bank',
            accessorKey: 'issuer_bank_name',
            header: () => <LabelText label={issuerBankLabel} />,
            meta: {
                headerLabel: issuerBankLabel,
                mobileLabel: issuerBankLabel,
                mobile: 'hidden',
            },
            cell: ({ row }) => (
                <span className="block max-w-44 truncate">
                    {row.original.issuer_bank_name}
                </span>
            ),
        },
        {
            id: 'issue_date',
            accessorKey: 'issue_date',
            header: () => <LabelText label={issueDateLabel} />,
            meta: {
                headerLabel: issueDateLabel,
                mobileLabel: issueDateLabel,
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="text-xs whitespace-nowrap">
                    {formatDate(row.original.issue_date, { fallback: '—' })}
                </span>
            ),
        },
        {
            id: 'maturity_date',
            accessorKey: 'maturity_date',
            header: () => <LabelText label={maturityDateLabel} />,
            meta: {
                headerLabel: maturityDateLabel,
                mobileLabel: maturityDateLabel,
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="text-xs whitespace-nowrap">
                    {formatDate(row.original.maturity_date, {
                        fallback: '—',
                    })}
                </span>
            ),
        },
        {
            id: 'amount',
            accessorKey: 'amount',
            header: () => (
                <div className="text-right">
                    <LabelText label={amountLabel} />
                </div>
            ),
            meta: {
                headerLabel: amountLabel,
                mobileLabel: amountLabel,
                mobile: 'amount',
                numeric: true,
                align: 'right',
            },
            cell: ({ row }) => (
                <div className="text-right font-medium whitespace-nowrap tabular-nums">
                    {formatCurrencyByRegionalSettings(row.original.amount, {
                        locale: FORMAT_LOCALE,
                        currency: row.original.currency_code,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    })}
                </div>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            header: () => <LabelText label={statusLabel} />,
            meta: {
                headerLabel: statusLabel,
                mobileLabel: statusLabel,
                mobile: 'badge',
            },
            cell: ({ row }) => (
                <PostDatedCheckStatusBadge status={row.original.status} />
            ),
        },
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
        },
    ];
}

'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { PettyCashFundRowActions } from '@/components/petty-cash/PettyCashFundRowActions';
import { PettyCashImprestIndicator } from '@/components/petty-cash/PettyCashImprestIndicator';
import { type PettyCashFund } from '@/types/treasury';
import {
    createActiveStatusColumn,
    createCurrencyColumn,
    createTextColumn,
} from '@/utils/columns';
import {
    createCustomActionsColumn,
    mobileCardMeta,
} from '@/utils/mobile-card-meta';
import { type ColumnDef } from '@tanstack/react-table';

interface PettyCashFundColumnOptions {
    onEdit: ((item: PettyCashFund) => void) | undefined;
    onDelete: ((item: PettyCashFund) => void) | undefined;
    onSummary: (item: PettyCashFund) => void;
}

const BRANCH_LABEL = { key: 'column.branch', fallback: 'Branch' };
const BALANCE_LABEL = { key: 'column.balance', fallback: 'Balance' };

export function pettyCashFundColumns({
    onEdit,
    onDelete,
    onSummary,
}: Readonly<PettyCashFundColumnOptions>): ColumnDef<PettyCashFund>[] {
    return [
        createTextColumn<PettyCashFund>({
            accessorKey: 'code',
            label: { key: 'column.code', fallback: 'Code' },
            primary: true,
            mobile: 'title',
            description: (row) => row.name,
        }),
        {
            id: 'branch',
            accessorFn: (row) => row.branch?.name ?? '-',
            header: () => <LabelText label={BRANCH_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: BRANCH_LABEL,
                ...mobileCardMeta('detail', BRANCH_LABEL),
            },
            cell: ({ row }) => <span>{row.original.branch?.name ?? '-'}</span>,
        },
        createCurrencyColumn<PettyCashFund>({
            accessorKey: 'imprest_limit',
            label: { key: 'column.imprest_limit', fallback: 'Imprest limit' },
            currency: 'IDR',
            mobile: 'detail',
        }),
        {
            id: 'imprest_usage',
            header: () => <LabelText label={BALANCE_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: BALANCE_LABEL,
                ...mobileCardMeta('detail', BALANCE_LABEL),
            },
            cell: ({ row }) => (
                <PettyCashImprestIndicator fund={row.original} />
            ),
        },
        createActiveStatusColumn<PettyCashFund>(),
        createCustomActionsColumn<PettyCashFund>((item) => (
            <PettyCashFundRowActions
                item={item}
                onEdit={onEdit}
                onDelete={onDelete}
                onSummary={onSummary}
            />
        )),
    ];
}

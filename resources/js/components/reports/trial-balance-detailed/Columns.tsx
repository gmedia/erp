'use client';

import { createReportTextColumn } from '@/components/common/ReportColumns';
import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { formatStatusLabel } from '@/lib/status-badge';
import { createCurrencyColumn } from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';

export type TrialBalanceDetailedItem = {
    account_id: number;
    account_code: string;
    account_name: string;
    account_type: string;
    opening_balance: string;
    debit_total: string;
    credit_total: string;
    closing_balance: string;
    debit_balance: string;
    credit_balance: string;
};

const ACCOUNT_TYPE_LABELS: Record<string, TranslatableLabel> = {
    asset: { key: 'filter.account_type_asset', fallback: 'Asset' },
    liability: { key: 'filter.account_type_liability', fallback: 'Liability' },
    equity: { key: 'filter.account_type_equity', fallback: 'Equity' },
    revenue: { key: 'filter.account_type_revenue', fallback: 'Revenue' },
    expense: { key: 'filter.account_type_expense', fallback: 'Expense' },
};

const renderAccountType = (value: string) => {
    const label = ACCOUNT_TYPE_LABELS[value];

    return label ? <LabelText label={label} /> : formatStatusLabel(value);
};

const currencyCol = (
    accessorKey: keyof TrialBalanceDetailedItem,
    label: TranslatableLabel,
) =>
    createCurrencyColumn<TrialBalanceDetailedItem>({
        accessorKey,
        label,
        locale: FORMAT_LOCALE,
        className: 'text-right',
    });

export const trialBalanceDetailedColumns: ColumnDef<TrialBalanceDetailedItem>[] =
    [
        {
            ...createReportTextColumn<TrialBalanceDetailedItem>({
                id: 'account_code',
                header: {
                    key: 'column.account_code',
                    fallback: 'Account Code',
                },
                getValue: (item) => item.account_code,
                sortable: true,
            }),
            meta: { identity: true },
        },
        createReportTextColumn<TrialBalanceDetailedItem>({
            id: 'account_name',
            header: { key: 'column.account_name', fallback: 'Account Name' },
            getValue: (item) => item.account_name,
            sortable: true,
            className: 'max-w-[6.5rem] 2xl:max-w-[12rem]',
        }),
        createReportTextColumn<TrialBalanceDetailedItem>({
            id: 'account_type',
            header: { key: 'column.type', fallback: 'Type' },
            getValue: (item) => renderAccountType(item.account_type),
            sortable: true,
        }),
        currencyCol('opening_balance', {
            key: 'column.opening_balance',
            fallback: 'Opening Balance',
        }),
        currencyCol('debit_total', { key: 'column.debit', fallback: 'Debit' }),
        currencyCol('credit_total', {
            key: 'column.credit',
            fallback: 'Credit',
        }),
        currencyCol('closing_balance', {
            key: 'column.closing_balance',
            fallback: 'Closing Balance',
        }),
        currencyCol('debit_balance', {
            key: 'column.debit_balance',
            fallback: 'Debit Balance',
        }),
        currencyCol('credit_balance', {
            key: 'column.credit_balance',
            fallback: 'Credit Balance',
        }),
    ];

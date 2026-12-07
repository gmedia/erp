'use client';

import {
    type BpjsRateConfig,
    type Pph21ProgressiveBracket,
    type Pph21PtkpConfig,
    type Pph21TerBracket,
} from '@/types/hr-payroll';
import {
    createActiveStatusColumn,
    createCurrencyColumn,
    createDateColumn,
    createNumberColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

const RATE_LABEL = { key: 'column.rate_percent', fallback: 'Rate (%)' };
const FROM_LABEL = {
    key: 'column.effective_from',
    fallback: 'Effective From',
};

export function terBracketColumns(): ColumnDef<Pph21TerBracket>[] {
    return [
        createTextColumn<Pph21TerBracket>({
            accessorKey: 'category',
            label: { key: 'column.ter_category', fallback: 'TER Category' },
            primary: true,
            mobile: 'title',
            enableSorting: false,
        }),
        createCurrencyColumn<Pph21TerBracket>({
            accessorKey: 'gross_from',
            label: { key: 'column.gross_from', fallback: 'Gross From' },
            currency: 'IDR',
            mobile: 'detail',
            enableSorting: false,
        }),
        createCurrencyColumn<Pph21TerBracket>({
            accessorKey: 'gross_to',
            label: { key: 'column.gross_to', fallback: 'Gross To' },
            currency: 'IDR',
            mobile: 'detail',
            enableSorting: false,
        }),
        createNumberColumn<Pph21TerBracket>({
            accessorKey: 'rate_percent',
            label: RATE_LABEL,
            mobile: 'amount',
            enableSorting: false,
            maximumFractionDigits: 4,
        }),
        createDateColumn<Pph21TerBracket>({
            accessorKey: 'effective_from',
            label: FROM_LABEL,
            mobile: 'detail',
            enableSorting: false,
        }),
    ];
}

export function progressiveBracketColumns(): ColumnDef<Pph21ProgressiveBracket>[] {
    return [
        createCurrencyColumn<Pph21ProgressiveBracket>({
            accessorKey: 'taxable_from',
            label: { key: 'column.taxable_from', fallback: 'Taxable From' },
            currency: 'IDR',
            mobile: 'title',
            enableSorting: false,
        }),
        createCurrencyColumn<Pph21ProgressiveBracket>({
            accessorKey: 'taxable_to',
            label: { key: 'column.taxable_to', fallback: 'Taxable To' },
            currency: 'IDR',
            mobile: 'detail',
            enableSorting: false,
        }),
        createNumberColumn<Pph21ProgressiveBracket>({
            accessorKey: 'rate_percent',
            label: RATE_LABEL,
            mobile: 'amount',
            enableSorting: false,
            maximumFractionDigits: 4,
        }),
        createDateColumn<Pph21ProgressiveBracket>({
            accessorKey: 'effective_from',
            label: FROM_LABEL,
            mobile: 'detail',
            enableSorting: false,
        }),
        createActiveStatusColumn<Pph21ProgressiveBracket>(),
    ];
}

export function ptkpColumns(): ColumnDef<Pph21PtkpConfig>[] {
    return [
        createTextColumn<Pph21PtkpConfig>({
            accessorKey: 'ptkp_code',
            label: { key: 'column.ptkp_code', fallback: 'PTKP Status' },
            primary: true,
            mobile: 'title',
            enableSorting: false,
        }),
        createTextColumn<Pph21PtkpConfig>({
            accessorKey: 'ter_category',
            label: { key: 'column.ter_category', fallback: 'TER Category' },
            mobile: 'detail',
            enableSorting: false,
        }),
        createCurrencyColumn<Pph21PtkpConfig>({
            accessorKey: 'annual_ptkp_amount',
            label: { key: 'column.annual_ptkp', fallback: 'Annual PTKP' },
            currency: 'IDR',
            mobile: 'amount',
            enableSorting: false,
        }),
        createNumberColumn<Pph21PtkpConfig>({
            accessorKey: 'biaya_jabatan_rate_percent',
            label: {
                key: 'column.biaya_jabatan_rate',
                fallback: 'Position Cost (%)',
            },
            mobile: 'detail',
            enableSorting: false,
        }),
        createCurrencyColumn<Pph21PtkpConfig>({
            accessorKey: 'biaya_jabatan_monthly_cap',
            label: {
                key: 'column.biaya_jabatan_monthly_cap',
                fallback: 'Monthly Cap',
            },
            currency: 'IDR',
            mobile: 'detail',
            enableSorting: false,
        }),
        createDateColumn<Pph21PtkpConfig>({
            accessorKey: 'effective_from',
            label: FROM_LABEL,
            mobile: 'hidden',
            enableSorting: false,
        }),
    ];
}

export function bpjsRateColumns(): ColumnDef<BpjsRateConfig>[] {
    return [
        createTextColumn<BpjsRateConfig>({
            accessorKey: 'name',
            label: { key: 'column.program', fallback: 'Program' },
            primary: true,
            mobile: 'title',
            enableSorting: false,
            description: (row) => row.program.toUpperCase(),
        }),
        createNumberColumn<BpjsRateConfig>({
            accessorKey: 'employer_rate_percent',
            label: {
                key: 'column.employer_rate',
                fallback: 'Employer Rate (%)',
            },
            mobile: 'detail',
            enableSorting: false,
            maximumFractionDigits: 4,
        }),
        createNumberColumn<BpjsRateConfig>({
            accessorKey: 'employee_rate_percent',
            label: {
                key: 'column.employee_rate',
                fallback: 'Employee Rate (%)',
            },
            mobile: 'detail',
            enableSorting: false,
            maximumFractionDigits: 4,
        }),
        createCurrencyColumn<BpjsRateConfig>({
            accessorKey: 'wage_cap',
            label: { key: 'column.wage_cap', fallback: 'Wage Cap' },
            currency: 'IDR',
            mobile: 'amount',
            enableSorting: false,
        }),
        createDateColumn<BpjsRateConfig>({
            accessorKey: 'effective_from',
            label: FROM_LABEL,
            mobile: 'detail',
            enableSorting: false,
        }),
        createActiveStatusColumn<BpjsRateConfig>(),
    ];
}

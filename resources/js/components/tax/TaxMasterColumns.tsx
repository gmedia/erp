'use client';

import { StatusText } from '@/components/common/StatusBadgeLabel';
import { LabelText, TranslatedText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    createActionsColumn,
    createDateColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

import { type TaxGroup, type TaxRule } from '@/types/tax';
import { formatPercent } from '@/utils/formatters';

export function isTaxRuleU6Approved(
    rule: Pick<TaxRule, 'consultant_approved_at'>,
): boolean {
    return rule.consultant_approved_at !== null;
}

export function TaxRuleU6StatusBadge({
    approved,
}: Readonly<{ approved: boolean }>) {
    return approved ? (
        <Badge variant="success">
            <TranslatedText k="tax_master.u6_approved" fallback="U6 Approved" />
        </Badge>
    ) : (
        <Badge variant="warning">
            <TranslatedText
                k="tax_master.u6_pending"
                fallback="Pending U6 Approval"
            />
        </Badge>
    );
}

function ActiveStatusBadge({ isActive }: Readonly<{ isActive: boolean }>) {
    return (
        <Badge variant={isActive ? 'success' : 'outline'}>
            <StatusText status={isActive ? 'active' : 'inactive'} />
        </Badge>
    );
}

export const taxGroupColumns: ColumnDef<TaxGroup>[] = [
    createTextColumn<TaxGroup>({
        accessorKey: 'code',
        label: { key: 'column.code', fallback: 'Code' },
        primary: true,
        mobile: 'title',
        description: (row) => row.name,
    }),
    {
        ...createTextColumn<TaxGroup>({
            accessorKey: 'tax_category',
            label: { key: 'column.category', fallback: 'Category' },
            mobile: 'detail',
        }),
        cell: ({ row }) => (
            <TranslatedText
                k={`form_fields.tax_groups.category_${row.original.tax_category}`}
                fallback={row.original.tax_category}
            />
        ),
    },
    {
        id: 'is_active',
        accessorFn: (row) => row.is_active,
        header: () => (
            <LabelText label={{ key: 'column.status', fallback: 'Status' }} />
        ),
        meta: {
            mobile: 'badge',
            mobileLabel: { key: 'column.status', fallback: 'Status' },
        },
        cell: ({ row }) => (
            <ActiveStatusBadge isActive={row.original.is_active} />
        ),
    },
    createDateColumn<TaxGroup>({
        accessorKey: 'updated_at',
        label: { key: 'column.updated_at', fallback: 'Updated At' },
        mobile: 'hidden',
    }),
    createActionsColumn<TaxGroup>(),
];

export function createTaxRuleColumns({
    canApproveU6,
    onApproveU6,
}: Readonly<{
    canApproveU6: boolean;
    onApproveU6: (rule: TaxRule) => void;
}>): ColumnDef<TaxRule>[] {
    const u6Column: ColumnDef<TaxRule> = {
        id: 'u6_status',
        header: () => (
            <LabelText label={{ key: 'column.u6_status', fallback: 'U6' }} />
        ),
        meta: {
            mobile: 'badge',
            mobileLabel: { key: 'column.u6_status', fallback: 'U6' },
        },
        cell: ({ row }) => {
            const approved = isTaxRuleU6Approved(row.original);
            return (
                <div className="flex items-center gap-2">
                    <TaxRuleU6StatusBadge approved={approved} />
                    {canApproveU6 && !approved && (
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            onClick={() => onApproveU6(row.original)}
                        >
                            <TranslatedText
                                k="tax_master.approve_u6_action"
                                fallback="Approve U6"
                            />
                        </Button>
                    )}
                </div>
            );
        },
    };

    return [
        createTextColumn<TaxRule>({
            accessorKey: 'code',
            label: { key: 'column.code', fallback: 'Code' },
            primary: true,
            mobile: 'title',
            description: (row) => row.name,
        }),
        {
            ...createTextColumn<TaxRule>({
                accessorKey: 'tax_type',
                label: { key: 'column.tax_type', fallback: 'Tax type' },
                mobile: 'detail',
            }),
            cell: ({ row }) => (
                <TranslatedText
                    k={`form_fields.tax_rules.tax_type_${row.original.tax_type}`}
                    fallback={row.original.tax_type}
                />
            ),
        },
        {
            ...createTextColumn<TaxRule>({
                accessorKey: 'rate_percent',
                label: { key: 'column.rate', fallback: 'Rate (%)' },
                mobile: 'detail',
            }),
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {formatPercent(row.original.rate_percent, {
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    })}
                </span>
            ),
        },
        createDateColumn<TaxRule>({
            accessorKey: 'effective_from',
            label: { key: 'column.effective_from', fallback: 'Effective from' },
            mobile: 'detail',
        }),
        u6Column,
        createActionsColumn<TaxRule>(),
    ];
}

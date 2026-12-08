'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { type Company } from '@/types/company';
import { createActionsColumn, createTextColumn } from '@/utils/columns';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import { type ColumnDef } from '@tanstack/react-table';
import { CONSOLIDATION_VARIANT, formatOwnership } from './company-helpers';

const PREFIX = 'page.companies';

export type CompanyColumnActions = {
    onView: (item: Company) => void;
    onEdit?: (item: Company) => void;
    onDelete?: (item: Company) => void;
};

function companyLabel(key: string, fallback: string) {
    return { key: `${PREFIX}.${key}`, fallback };
}

/** Kolom turunan (bukan accessor field langsung): header + peran kartu ponsel. */
function derivedColumn(
    id: string,
    label: ReturnType<typeof companyLabel>,
    role: 'detail' | 'badge',
    cell: ColumnDef<Company>['cell'],
    accessorFn: (row: Company) => string = () => '',
): ColumnDef<Company> {
    return {
        id,
        accessorFn,
        enableSorting: false,
        header: () => <LabelText label={label} />,
        meta: { headerLabel: label, ...mobileCardMeta(role, label) },
        cell,
    };
}

export function createCompanyColumns(
    actions: CompanyColumnActions,
): ColumnDef<Company>[] {
    return [
        createTextColumn<Company>({
            accessorKey: 'code',
            label: companyLabel('col_code', 'Code'),
            primary: true,
            mobile: 'title',
        }),
        createTextColumn<Company>({
            accessorKey: 'name',
            label: companyLabel('col_name', 'Name'),
            description: (row) =>
                row.legal_name && row.legal_name !== row.name
                    ? row.legal_name
                    : null,
            mobile: 'subtitle',
        }),
        derivedColumn(
            'parent',
            companyLabel('col_parent', 'Parent Company'),
            'detail',
            ({ row }) =>
                row.original.parent_company ? (
                    <div className="max-w-56 min-w-0 text-left">
                        <div className="truncate font-medium">
                            {row.original.parent_company.code}
                        </div>
                        <div className="truncate text-xs text-muted-foreground">
                            {row.original.parent_company.name}
                        </div>
                    </div>
                ) : (
                    <span className="text-muted-foreground">
                        <LabelText
                            label={companyLabel(
                                'no_parent',
                                'Top-level entity',
                            )}
                        />
                    </span>
                ),
            (row) => row.parent_company?.name ?? '',
        ),
        derivedColumn(
            'base_currency',
            companyLabel('col_currency', 'Base Currency'),
            'detail',
            ({ row }) =>
                row.original.base_currency ? (
                    <Badge variant="outline">
                        {row.original.base_currency.code}
                    </Badge>
                ) : (
                    '-'
                ),
            (row) => row.base_currency?.code ?? '',
        ),
        derivedColumn(
            'ownership_percentage',
            companyLabel('col_ownership', 'Ownership'),
            'detail',
            ({ row }) => (
                <span className="tabular-nums">
                    {formatOwnership(row.original.ownership_percentage)}
                </span>
            ),
            (row) => row.ownership_percentage,
        ),
        derivedColumn(
            'consolidation_method',
            companyLabel('col_consolidation', 'Consolidation'),
            'badge',
            ({ row }) => (
                <Badge
                    variant={
                        CONSOLIDATION_VARIANT[row.original.consolidation_method]
                    }
                >
                    <LabelText
                        label={companyLabel(
                            `consolidation_${row.original.consolidation_method}`,
                            row.original.consolidation_method,
                        )}
                    />
                </Badge>
            ),
            (row) => row.consolidation_method,
        ),
        derivedColumn(
            'tax',
            companyLabel('col_tax', 'Tax Status'),
            'detail',
            ({ row }) => (
                <Badge variant={row.original.is_pkp ? 'info' : 'neutral'}>
                    <LabelText
                        label={
                            row.original.is_pkp
                                ? companyLabel('badge_pkp', 'PKP')
                                : companyLabel('badge_non_pkp', 'Non-PKP')
                        }
                    />
                </Badge>
            ),
            (row) => (row.is_pkp ? 'pkp' : 'non-pkp'),
        ),
        derivedColumn(
            'is_active',
            companyLabel('col_status', 'Status'),
            'badge',
            ({ row }) => (
                <div className="flex flex-wrap items-center gap-1">
                    <Badge
                        variant={row.original.is_active ? 'success' : 'neutral'}
                    >
                        <LabelText
                            label={
                                row.original.is_active
                                    ? companyLabel('status_active', 'Active')
                                    : companyLabel(
                                          'status_inactive',
                                          'Inactive',
                                      )
                            }
                        />
                    </Badge>
                    {row.original.is_default ? (
                        <Badge variant="info">
                            <LabelText
                                label={companyLabel('badge_default', 'Default')}
                            />
                        </Badge>
                    ) : null}
                </div>
            ),
            (row) => (row.is_active ? 'active' : 'inactive'),
        ),
        createActionsColumn<Company>({
            onView: actions.onView,
            onEdit: actions.onEdit,
            onDelete: actions.onDelete,
            // Perusahaan default tidak dapat dihapus (backend juga menolak dengan 422).
            canDelete: (item) => !item.is_default,
        }),
    ];
}

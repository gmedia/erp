'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { createMetaColumn } from '@/components/hr-overtime/hr-overtime-helpers';
import { formatDate } from '@/lib/utils';
import { createActionsColumn, createTextColumn } from '@/utils/columns';
import type { ColumnDef } from '@tanstack/react-table';
import { ProjectStatusBadge } from './ProjectBadges';
import { ProjectMoney } from './ProjectMoney';
import type { ProjectItem } from './project-types';

export interface ProjectColumnActions {
    onEdit?: (item: ProjectItem) => void;
    onDelete?: (item: ProjectItem) => void;
}

export function projectDetailPath(item: Pick<ProjectItem, 'ulid'>): string {
    return `/projects/${item.ulid}`;
}

function ProjectPeriod({ item }: Readonly<{ item: ProjectItem }>) {
    if (!item.start_date && !item.target_end_date) {
        return <span className="text-muted-foreground">-</span>;
    }

    return (
        <span className="whitespace-nowrap">
            {item.start_date ? formatDate(item.start_date) : '-'}
            {' – '}
            {item.target_end_date ? formatDate(item.target_end_date) : '-'}
        </span>
    );
}

export function createProjectColumns({
    onEdit,
    onDelete,
}: ProjectColumnActions): ColumnDef<ProjectItem>[] {
    return [
        createTextColumn<ProjectItem>({
            accessorKey: 'project_number',
            label: {
                key: 'page.projects.column.project_number',
                fallback: 'Project No.',
            },
            mobile: 'title',
            primary: true,
            description: (row) => row.name,
        }),
        createMetaColumn<ProjectItem>({
            id: 'customer',
            accessor: (row) => row.customer?.name ?? '',
            label: {
                key: 'page.projects.column.customer',
                fallback: 'Customer',
            },
            mobile: 'subtitle',
            cell: ({ row }) => row.original.customer?.name ?? '-',
        }),
        createMetaColumn<ProjectItem>({
            id: 'period',
            accessor: (row) => row.start_date ?? '',
            label: {
                key: 'page.projects.column.period',
                fallback: 'Period',
            },
            mobile: 'detail',
            cell: ({ row }) => <ProjectPeriod item={row.original} />,
        }),
        createMetaColumn<ProjectItem>({
            id: 'billing_type',
            accessor: 'billing_type',
            label: {
                key: 'page.projects.column.billing_type',
                fallback: 'Billing',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <LabelText
                    label={{
                        key: `page.projects.billing.${row.original.billing_type}`,
                        fallback: row.original.billing_type,
                    }}
                />
            ),
        }),
        createMetaColumn<ProjectItem>({
            id: 'contract_value',
            accessor: 'contract_value',
            label: {
                key: 'page.projects.column.contract_value',
                fallback: 'Contract Value',
            },
            mobile: 'amount',
            cell: ({ row }) => (
                <div className="text-right font-medium">
                    <ProjectMoney
                        value={row.original.contract_value}
                        currency={row.original.currency?.code}
                    />
                </div>
            ),
        }),
        createMetaColumn<ProjectItem>({
            id: 'status',
            accessor: 'status',
            label: { key: 'page.projects.column.status', fallback: 'Status' },
            mobile: 'badge',
            cell: ({ row }) => (
                <ProjectStatusBadge status={row.original.status} />
            ),
        }),
        createActionsColumn<ProjectItem>({
            viewPath: projectDetailPath,
            onEdit,
            onDelete,
        }),
    ];
}

import { EntityTypeLabel } from '@/components/common/EntityTypeLabel';
import { StatusText } from '@/components/common/StatusBadgeLabel';
import { Badge } from '@/components/ui/badge';
import { statusBadgeVariant } from '@/lib/status-badge';
import {
    createActionsColumn,
    createSelectColumn,
    createSortingHeader,
} from '@/utils/columns';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import { type ColumnDef } from '@tanstack/react-table';

import { type ApprovalFlow } from '@/types/entity';

export const approvalFlowColumns: ColumnDef<ApprovalFlow>[] = [
    createSelectColumn<ApprovalFlow>(),
    {
        accessorKey: 'code',
        ...createSortingHeader('Code'),
        meta: mobileCardMeta('subtitle', {
            key: 'column.code',
            fallback: 'Code',
        }),
    },
    {
        accessorKey: 'name',
        ...createSortingHeader('Name'),
        meta: mobileCardMeta('title', {
            key: 'column.name',
            fallback: 'Name',
        }),
    },
    {
        accessorKey: 'approvable_type',
        ...createSortingHeader({
            key: 'column.approvable_type',
            fallback: 'Approvable Type',
        }),
        meta: mobileCardMeta('detail', {
            key: 'column.approvable_type',
            fallback: 'Approvable Type',
        }),
        cell: ({ row }) => (
            <span>
                <EntityTypeLabel
                    entityType={row.getValue('approvable_type') as string}
                />
            </span>
        ),
    },
    {
        accessorKey: 'is_active',
        ...createSortingHeader('Status'),
        meta: mobileCardMeta('badge', {
            key: 'column.status',
            fallback: 'Status',
        }),
        cell: ({ row }) => {
            const isActive = row.getValue('is_active') as boolean;
            return (
                <Badge
                    variant={statusBadgeVariant(
                        isActive ? 'active' : 'inactive',
                    )}
                >
                    <StatusText status={isActive ? 'active' : 'inactive'} />
                </Badge>
            );
        },
    },
    {
        accessorKey: 'created_at',
        ...createSortingHeader('Created At'),
        meta: mobileCardMeta('detail', {
            key: 'column.created_at',
            fallback: 'Created At',
        }),
        cell: ({ row }) => {
            const dateStr = row.getValue('created_at') as string;
            return formatDateTimeByRegionalSettings(dateStr, {
                fallback: '',
            });
        },
    },
    createActionsColumn<ApprovalFlow>(),
];

import { StatusText } from '@/components/common/StatusBadgeLabel';
import { Badge } from '@/components/ui/badge';
import { formatClassName, statusBadgeVariant } from '@/lib/status-badge';
import { type Pipeline } from '@/types/entity';
import {
    createActionsColumn,
    createSelectColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

const renderStatusCell = ({ row }: { row: { original: Pipeline } }) => {
    const is_active = row.original.is_active;
    return (
        <Badge variant={statusBadgeVariant(is_active ? 'active' : 'inactive')}>
            <StatusText status={is_active ? 'active' : 'inactive'} />
        </Badge>
    );
};

export const pipelineColumns: ColumnDef<Pipeline>[] = [
    createSelectColumn<Pipeline>(),
    createTextColumn<Pipeline>({
        accessorKey: 'name',
        label: 'Name',
        primary: true,
        mobile: 'title',
        mobileLabel: { key: 'column.name', fallback: 'Name' },
    }),
    {
        accessorKey: 'code',
        ...createSortingHeader('Code'),
        meta: mobileCardMeta('subtitle', {
            key: 'column.code',
            fallback: 'Code',
        }),
        cell: ({ row }) => (
            <span className="font-mono text-xs text-muted-foreground">
                {row.original.code}
            </span>
        ),
    },
    {
        accessorKey: 'entity_type',
        ...createSortingHeader('Entity'),
        meta: mobileCardMeta('detail', {
            key: 'column.entity_type',
            fallback: 'Entity Type',
        }),
        cell: ({ row }: { row: { original: Pipeline } }) => (
            <span>{formatClassName(row.original.entity_type)}</span>
        ),
    },
    {
        accessorKey: 'version',
        ...createSortingHeader('Version'),
        meta: mobileCardMeta('detail', {
            key: 'column.version',
            fallback: 'Version',
        }),
    },
    {
        accessorKey: 'created_by',
        ...createSortingHeader('Creator'),
        meta: mobileCardMeta('detail', {
            key: 'column.creator',
            fallback: 'Creator',
        }),
        cell: ({ row }: { row: { original: Pipeline } }) =>
            row.original.created_by?.name || 'System',
    },
    {
        accessorKey: 'is_active',
        ...createSortingHeader('Status'),
        meta: mobileCardMeta('badge', {
            key: 'column.status',
            fallback: 'Status',
        }),
        cell: renderStatusCell,
    },
    createActionsColumn<Pipeline>(),
];

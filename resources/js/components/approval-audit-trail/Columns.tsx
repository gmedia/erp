import { GenericActions } from '@/components/common/ActionsDropdown';
import { Badge } from '@/components/ui/badge';
import {
    approvalEventBadgeVariant,
    formatClassName,
    formatStatusLabel,
} from '@/lib/status-badge';
import { createSortingHeader } from '@/utils/columns';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

export interface ApprovalAuditTrailItem {
    id: number;
    approval_request_id: number | null;
    approvable_type: string;
    approvable_type_short: string;
    approvable_id: number;
    approvable_number: string | null;
    event: string;
    actor_user_id: number | null;
    actor_user_name: string;
    step_order: number | null;
    metadata: Record<string, unknown> | null;
    ip_address: string | null;
    user_agent: string | null;
    created_at: string;
}

interface ColumnsProps {
    onViewDetail: (item: ApprovalAuditTrailItem) => void;
}

export const createApprovalAuditTrailColumns = ({
    onViewDetail,
}: ColumnsProps): ColumnDef<ApprovalAuditTrailItem>[] => [
    {
        accessorKey: 'created_at',
        ...createSortingHeader('Date'),
        meta: mobileCardMeta('detail', {
            key: 'column.date',
            fallback: 'Date',
        }),
        cell: ({ row }) => {
            const date = row.getValue('created_at') as string;
            return <div>{formatDateTimeByRegionalSettings(date)}</div>;
        },
    },
    {
        accessorKey: 'approvable_type',
        ...createSortingHeader('Document Type'),
        meta: mobileCardMeta('detail', {
            key: 'column.document_type',
            fallback: 'Document Type',
        }),
        cell: ({ row }) => (
            <div>{formatClassName(row.original.approvable_type)}</div>
        ),
    },
    {
        accessorKey: 'approvable_id',
        ...createSortingHeader('Document ID'),
        meta: mobileCardMeta('title', {
            key: 'column.document_id',
            fallback: 'Document ID',
        }),
        cell: ({ row }) => (
            <div title={`#${row.original.approvable_id}`}>
                {row.original.approvable_number ??
                    `#${row.original.approvable_id}`}
            </div>
        ),
    },
    {
        accessorKey: 'event',
        ...createSortingHeader('Event'),
        meta: mobileCardMeta('badge', {
            key: 'column.event',
            fallback: 'Event',
        }),
        cell: ({ row }) => {
            const eventStr = row.getValue('event') as string;
            const formatted = eventStr ? formatStatusLabel(eventStr) : '-';
            return (
                <Badge variant={approvalEventBadgeVariant(eventStr)}>
                    {formatted}
                </Badge>
            );
        },
    },
    {
        accessorKey: 'actor_user_id',
        ...createSortingHeader('Actor'),
        meta: mobileCardMeta('subtitle', {
            key: 'column.actor',
            fallback: 'Actor',
        }),
        cell: ({ row }) => <div>{row.original.actor_user_name}</div>,
    },
    {
        accessorKey: 'step_order',
        header: 'Step',
        meta: mobileCardMeta('detail', {
            key: 'column.step',
            fallback: 'Step',
        }),
        cell: ({ row }) => <div>{row.getValue('step_order') || '-'}</div>,
        enableSorting: false,
    },
    {
        id: 'actions',
        cell: ({ row }) => {
            const item = row.original;
            return <GenericActions item={item} onView={onViewDetail} />;
        },
    },
];

import { GenericActions } from '@/components/common/ActionsDropdown';
import { EntityTypeLabel } from '@/components/common/EntityTypeLabel';
import { LabelText, TranslatedText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import {
    pipelineStateTranslationKey,
    pipelineTransitionTranslationKey,
    statusBadgeVariant,
} from '@/lib/status-badge';
import { createSortingHeader } from '@/utils/columns';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

export interface PipelineAuditTrailItem {
    id: number;
    pipeline_entity_state_id: number;
    entity_type: string;
    entity_type_short: string;
    entity_id: string;
    entity_number: string | null;
    pipeline_name: string | null;
    from_state_id: number | null;
    from_state_name: string | null;
    from_state_code: string | null;
    from_state_color: string | null;
    to_state_id: number | null;
    to_state_name: string | null;
    to_state_code: string | null;
    to_state_color: string | null;
    transition_id: number | null;
    transition_name: string | null;
    transition_code: string | null;
    performed_by: number | null;
    performed_by_name: string;
    comment: string | null;
    metadata: Record<string, unknown> | null;
    ip_address: string | null;
    user_agent: string | null;
    created_at: string;
}

interface ColumnsProps {
    onViewDetail: (item: PipelineAuditTrailItem) => void;
}

function PipelineStateBadge({
    name,
    code,
    empty = 'Initial',
}: Readonly<{
    name: string | null;
    code: string | null;
    empty?: 'Initial' | '-';
}>) {
    if (!name) {
        return empty === 'Initial' ? (
            <Badge variant="outline">
                <TranslatedText k="column.initial" fallback="Initial" />
            </Badge>
        ) : (
            <>{empty}</>
        );
    }

    const key = pipelineStateTranslationKey(code);

    return (
        <Badge variant={statusBadgeVariant(name)}>
            <span
                aria-hidden
                className="size-2 shrink-0 rounded-full bg-current"
            />
            {key ? <TranslatedText k={key} fallback={name} /> : name}
        </Badge>
    );
}

export const createPipelineAuditTrailColumns = ({
    onViewDetail,
}: ColumnsProps): ColumnDef<PipelineAuditTrailItem>[] => [
    {
        accessorKey: 'created_at',
        ...createSortingHeader({ key: 'column.date', fallback: 'Date' }),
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
        accessorKey: 'pipeline_name',
        header: () => (
            <LabelText
                label={{ key: 'column.pipeline', fallback: 'Pipeline' }}
            />
        ),
        meta: mobileCardMeta('subtitle', {
            key: 'column.pipeline',
            fallback: 'Pipeline',
        }),
        cell: ({ row }) => (
            <div className="font-medium">
                {row.getValue('pipeline_name') || '-'}
            </div>
        ),
        enableSorting: false,
    },
    {
        accessorKey: 'entity_type',
        ...createSortingHeader({
            key: 'column.entity_type',
            fallback: 'Entity Type',
        }),
        meta: mobileCardMeta('detail', {
            key: 'column.entity_type',
            fallback: 'Entity Type',
        }),
        cell: ({ row }) => (
            <div>
                <EntityTypeLabel entityType={row.original.entity_type} />
            </div>
        ),
    },
    {
        accessorKey: 'entity_id',
        header: () => (
            <LabelText
                label={{ key: 'column.entity_id', fallback: 'Entity ID' }}
            />
        ),
        meta: mobileCardMeta('title', {
            key: 'column.entity',
            fallback: 'Entity',
        }),
        cell: ({ row }) => (
            <div title={`#${row.original.entity_id}`}>
                {row.original.entity_number ?? `#${row.original.entity_id}`}
            </div>
        ),
        enableSorting: false,
    },
    {
        accessorKey: 'from_state_name',
        header: () => (
            <LabelText
                label={{ key: 'column.from_state', fallback: 'From State' }}
            />
        ),
        meta: mobileCardMeta('hidden'),
        cell: ({ row }) => (
            <PipelineStateBadge
                name={row.getValue('from_state_name') as string | null}
                code={row.original.from_state_code}
            />
        ),
        enableSorting: false,
    },
    {
        accessorKey: 'to_state_name',
        header: () => (
            <LabelText
                label={{ key: 'column.to_state', fallback: 'To State' }}
            />
        ),
        meta: mobileCardMeta('badge', {
            key: 'column.status',
            fallback: 'Status',
        }),
        cell: ({ row }) => (
            <PipelineStateBadge
                name={row.getValue('to_state_name') as string | null}
                code={row.original.to_state_code}
                empty="-"
            />
        ),
        enableSorting: false,
    },
    {
        accessorKey: 'transition_name',
        header: () => (
            <LabelText
                label={{ key: 'column.transition', fallback: 'Transition' }}
            />
        ),
        meta: mobileCardMeta('hidden'),
        cell: ({ row }) => {
            const name = row.getValue('transition_name') as string | null;
            if (!name) return <div>-</div>;
            const key = pipelineTransitionTranslationKey(
                row.original.transition_code,
            );
            return (
                <div>
                    {key ? <TranslatedText k={key} fallback={name} /> : name}
                </div>
            );
        },
        enableSorting: false,
    },
    {
        accessorKey: 'performed_by',
        ...createSortingHeader({
            key: 'column.performed_by',
            fallback: 'Performed By',
        }),
        meta: mobileCardMeta('detail', {
            key: 'column.performed_by',
            fallback: 'Performed By',
        }),
        cell: ({ row }) => <div>{row.original.performed_by_name}</div>,
    },
    {
        accessorKey: 'comment',
        header: () => (
            <LabelText label={{ key: 'column.comment', fallback: 'Comment' }} />
        ),
        meta: mobileCardMeta('hidden'),
        cell: ({ row }) => {
            const comment = row.getValue('comment') as string | null;
            if (!comment) return '-';
            return (
                <div className="max-w-[200px] truncate" title={comment}>
                    {comment}
                </div>
            );
        },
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

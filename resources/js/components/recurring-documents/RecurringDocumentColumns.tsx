'use client';

import {
    financeActionsColumn,
    financeColumn,
} from '@/components/finance/finance-columns';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDate } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import {
    documentTypeLabel,
    frequencyLabel,
    modeLabel,
    statusLabel,
    type RecurringDocument,
    type RecurringDocumentFrequency,
    type RecurringDocumentMode,
    type RecurringDocumentStatus,
    type RecurringDocumentType,
} from './types';

const STATUS_VARIANT: Record<RecurringDocumentStatus, BadgeVariant> = {
    active: 'success',
    paused: 'warning',
    completed: 'info',
    cancelled: 'destructive-soft',
};

export function RecurringDocumentStatusBadge({
    status,
}: Readonly<{ status: RecurringDocumentStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANT[status] ?? 'neutral'}>
            {statusLabel(t, status)}
        </Badge>
    );
}

function DocumentTypeBadge({
    type,
}: Readonly<{ type: RecurringDocumentType }>) {
    const { t } = useTranslation();

    return <Badge variant="neutral">{documentTypeLabel(t, type)}</Badge>;
}

function ScheduleCell({
    frequency,
    interval,
}: Readonly<{
    frequency: RecurringDocumentFrequency;
    interval: number;
}>) {
    const { t } = useTranslation();

    return (
        <span className="text-xs whitespace-nowrap">
            {frequencyLabel(t, frequency)} x {interval}
        </span>
    );
}

function ModeCell({ mode }: Readonly<{ mode: RecurringDocumentMode }>) {
    const { t } = useTranslation();

    return <span className="text-xs">{modeLabel(t, mode)}</span>;
}

export const recurringDocumentColumns: ColumnDef<RecurringDocument>[] = [
    financeColumn<RecurringDocument>({
        id: 'code',
        label: {
            key: 'recurring_documents.ui.column.code_name',
            fallback: 'Code / Name',
        },
        accessorKey: 'code',
        mobile: 'title',
        identity: true,
        cell: (document) => (
            <div className="min-w-0">
                <div className="font-medium text-foreground">
                    {document.code}
                </div>
                <div className="max-w-72 truncate text-xs text-muted-foreground">
                    {document.name}
                </div>
            </div>
        ),
    }),
    financeColumn<RecurringDocument>({
        id: 'document_type',
        label: {
            key: 'recurring_documents.ui.column.document_type',
            fallback: 'Type',
        },
        accessorKey: 'document_type',
        mobile: 'badge',
        cell: (document) => <DocumentTypeBadge type={document.document_type} />,
    }),
    financeColumn<RecurringDocument>({
        id: 'partner',
        label: {
            key: 'recurring_documents.ui.column.partner',
            fallback: 'Customer / Supplier',
        },
        accessorFn: (document) =>
            document.customer?.name ?? document.supplier?.name ?? '',
        mobile: 'subtitle',
        cell: (document) => (
            <div className="max-w-56 min-w-0">
                <div className="truncate">
                    {document.customer?.name ?? document.supplier?.name ?? '—'}
                </div>
                {document.branch?.name ? (
                    <div className="truncate text-xs text-muted-foreground">
                        {document.branch.name}
                    </div>
                ) : null}
            </div>
        ),
    }),
    financeColumn<RecurringDocument>({
        id: 'frequency',
        label: {
            key: 'recurring_documents.ui.column.frequency',
            fallback: 'Schedule',
        },
        accessorKey: 'frequency',
        mobile: 'detail',
        cell: (document) => (
            <ScheduleCell
                frequency={document.frequency}
                interval={document.interval_count}
            />
        ),
    }),
    financeColumn<RecurringDocument>({
        id: 'next_run',
        label: {
            key: 'recurring_documents.ui.column.next_run',
            fallback: 'Next Run',
        },
        accessorKey: 'next_run_date',
        mobile: 'detail',
        cell: (document) => (
            <span className="text-xs whitespace-nowrap tabular-nums">
                {formatDate(document.next_run_date, { fallback: '—' })}
            </span>
        ),
    }),
    financeColumn<RecurringDocument>({
        id: 'runs',
        label: {
            key: 'recurring_documents.ui.column.runs',
            fallback: 'Runs',
        },
        accessorKey: 'run_count',
        mobile: 'detail',
        numeric: true,
        cell: (document) => (
            <span className="tabular-nums">
                {document.max_occurrences !== null
                    ? `${document.run_count} / ${document.max_occurrences}`
                    : String(document.run_count)}
            </span>
        ),
    }),
    financeColumn<RecurringDocument>({
        id: 'mode',
        label: {
            key: 'recurring_documents.ui.column.mode',
            fallback: 'Mode',
        },
        accessorKey: 'generation_mode',
        mobile: 'detail',
        cell: (document) => <ModeCell mode={document.generation_mode} />,
    }),
    financeColumn<RecurringDocument>({
        id: 'status',
        label: {
            key: 'recurring_documents.ui.column.status',
            fallback: 'Status',
        },
        accessorKey: 'status',
        mobile: 'badge',
        cell: (document) => (
            <RecurringDocumentStatusBadge status={document.status} />
        ),
    }),
    financeActionsColumn<RecurringDocument>(),
];

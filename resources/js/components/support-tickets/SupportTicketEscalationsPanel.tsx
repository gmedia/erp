'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { useTranslation } from '@/contexts/i18n-context';
import { supportTicketEscalationColumns } from './SupportTicketEscalationColumns';
import {
    ESCALATION_LEVELS,
    ESCALATION_SLA_TYPES,
    SUPPORT_TICKET_ESCALATIONS_ENDPOINT,
    SUPPORT_TICKET_ESCALATIONS_QUERY_KEY,
    type SupportTicketEscalation,
} from './types';

const LIST_PARAMS = {
    level: 'level',
    sla_type: 'sla_type',
} as const;

const FILTER_FIELDS: FieldDescriptor[] = [
    createSelectFilterField(
        'level',
        {
            key: 'support_tickets.escalations.filter.level',
            fallback: 'Level',
        },
        translatedOptions(
            'support_tickets.escalation.level.',
            ESCALATION_LEVELS.map((value) => [value, value] as const),
        ),
        {
            key: 'support_tickets.escalations.filter.all_levels',
            fallback: 'All levels',
        },
    ),
    createSelectFilterField(
        'sla_type',
        {
            key: 'support_tickets.escalations.filter.sla_type',
            fallback: 'SLA type',
        },
        translatedOptions(
            'support_tickets.escalation.sla_type.',
            ESCALATION_SLA_TYPES.map((value) => [value, value] as const),
        ),
        {
            key: 'support_tickets.escalations.filter.all_sla_types',
            fallback: 'All SLA types',
        },
    ),
];

export function SupportTicketEscalationsPanel() {
    const { t } = useTranslation();
    const { table, query, filters, pagination, rows, applyFilters, reset } =
        useFinanceList<SupportTicketEscalation>({
            endpoint: SUPPORT_TICKET_ESCALATIONS_ENDPOINT,
            queryKey: SUPPORT_TICKET_ESCALATIONS_QUERY_KEY,
            params: LIST_PARAMS,
        });

    return (
        <div className="flex flex-col gap-3">
            <div>
                <h2 className="text-base font-semibold text-foreground">
                    {t('support_tickets.escalations.title')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t('support_tickets.escalations.description')}
                </p>
            </div>

            {query.isError ? (
                <PageBanner
                    tone="destructive"
                    title={t('support_tickets.escalations.load_error')}
                />
            ) : null}

            <DataTable<SupportTicketEscalation>
                columns={supportTicketEscalationColumns}
                data={rows}
                pagination={pagination}
                onPageChange={table.setPage}
                onPageSizeChange={table.onPageSizeChange}
                onSearchChange={table.onSearchChange}
                isLoading={query.isLoading}
                filterValue={table.search}
                filters={filters}
                onFilterChange={applyFilters}
                onResetFilters={reset}
                filterFields={FILTER_FIELDS}
                searchPlaceholder={t(
                    'support_tickets.escalations.search_placeholder',
                )}
                emptyState={t('support_tickets.escalations.empty')}
            />
        </div>
    );
}

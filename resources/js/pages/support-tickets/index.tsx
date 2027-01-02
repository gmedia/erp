'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { supportTicketColumns } from '@/components/support-tickets/SupportTicketColumns';
import { SupportTicketEscalationsPanel } from '@/components/support-tickets/SupportTicketEscalationsPanel';
import { SupportTicketFormDialog } from '@/components/support-tickets/SupportTicketFormDialog';
import { SupportTicketRoutingRulesPanel } from '@/components/support-tickets/SupportTicketRoutingRulesPanel';
import {
    SUPPORT_TICKETS_ENDPOINT,
    SUPPORT_TICKETS_QUERY_KEY,
    TICKET_CATEGORIES,
    TICKET_PRIORITIES,
    TICKET_SLA_STATES,
    TICKET_STATUSES,
    type SupportTicket,
} from '@/components/support-tickets/types';
import { useSupportTicketMutations } from '@/components/support-tickets/useSupportTickets';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useNavigate } from 'react-router-dom';

const LIST_PARAMS = {
    status: 'status',
    priority: 'priority',
    category: 'category',
    sla_state: 'sla_state',
} as const;

const options = (prefix: string, values: readonly string[]) =>
    translatedOptions(
        `support_tickets.${prefix}.`,
        values.map((value) => [value, value] as const),
    );

const FILTER_FIELDS: FieldDescriptor[] = [
    createSelectFilterField(
        'status',
        { key: 'support_tickets.column.status', fallback: 'Status' },
        options('status', TICKET_STATUSES),
        {
            key: 'support_tickets.filter.all_statuses',
            fallback: 'All statuses',
        },
    ),
    createSelectFilterField(
        'priority',
        { key: 'support_tickets.column.priority', fallback: 'Priority' },
        options('priority', TICKET_PRIORITIES),
        {
            key: 'support_tickets.filter.all_priorities',
            fallback: 'All priorities',
        },
    ),
    createSelectFilterField(
        'category',
        { key: 'support_tickets.column.category', fallback: 'Category' },
        options('category', TICKET_CATEGORIES),
        {
            key: 'support_tickets.filter.all_categories',
            fallback: 'All categories',
        },
    ),
    createSelectFilterField(
        'sla_state',
        { key: 'support_tickets.column.sla', fallback: 'SLA' },
        options('sla', TICKET_SLA_STATES),
        { key: 'support_tickets.filter.all_sla', fallback: 'All SLA states' },
    ),
];

export default function SupportTicketsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const [formOpen, setFormOpen] = useState(false);
    const { create } = useSupportTicketMutations();
    const { table, query, filters, pagination, rows, applyFilters, reset } =
        useFinanceList<SupportTicket>({
            endpoint: SUPPORT_TICKETS_ENDPOINT,
            queryKey: SUPPORT_TICKETS_QUERY_KEY,
            params: LIST_PARAMS,
        });

    return (
        <>
            <Helmet>
                <title>{t('support_tickets.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('support_tickets.title'),
                        href: '/support-tickets',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('support_tickets.title')}
                        description={t('support_tickets.page_description')}
                    />
                    <Tabs defaultValue="tickets" className="gap-3">
                        <TabsList>
                            <TabsTrigger value="tickets">
                                {t('support_tickets.tab.tickets')}
                            </TabsTrigger>
                            {can('support_ticket.manage_routing') ? (
                                <TabsTrigger value="routing">
                                    {t('support_tickets.tab.routing')}
                                </TabsTrigger>
                            ) : null}
                            {can('support_ticket.view_escalations') ? (
                                <TabsTrigger value="escalations">
                                    {t('support_tickets.tab.escalations')}
                                </TabsTrigger>
                            ) : null}
                        </TabsList>
                        <TabsContent value="tickets">
                            {query.isError ? (
                                <PageBanner
                                    tone="destructive"
                                    title={t('support_tickets.load_error')}
                                />
                            ) : null}
                            <DataTable<SupportTicket>
                                columns={supportTicketColumns}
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
                                    'support_tickets.search_placeholder',
                                )}
                                onAdd={
                                    can('support_ticket.create')
                                        ? () => setFormOpen(true)
                                        : undefined
                                }
                                emptyState={t('support_tickets.empty')}
                                getExtraActionItems={(ticket) => [
                                    <DropdownMenuItem
                                        key="view"
                                        onClick={() =>
                                            void navigate(
                                                `/support-tickets/${ticket.ulid}`,
                                            )
                                        }
                                    >
                                        {t('support_tickets.action.view')}
                                    </DropdownMenuItem>,
                                ]}
                            />
                        </TabsContent>
                        {can('support_ticket.manage_routing') ? (
                            <TabsContent value="routing">
                                <SupportTicketRoutingRulesPanel />
                            </TabsContent>
                        ) : null}
                        {can('support_ticket.view_escalations') ? (
                            <TabsContent value="escalations">
                                <SupportTicketEscalationsPanel />
                            </TabsContent>
                        ) : null}
                    </Tabs>
                </div>
            </AppLayout>

            {formOpen ? (
                <SupportTicketFormDialog
                    isSaving={create.isPending}
                    onClose={() => setFormOpen(false)}
                    onSubmit={(payload) => create.mutateAsync(payload)}
                />
            ) : null}
        </>
    );
}

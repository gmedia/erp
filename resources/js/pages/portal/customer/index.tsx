'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { formatPaymentAmount } from '@/components/payments/PaymentIntentPanel';
import { PortalInvoiceDetailDialog } from '@/components/portal/PortalInvoiceDetailDialog';
import { PortalOrderDetailDialog } from '@/components/portal/PortalOrderDetailDialog';
import { PortalPayInvoiceDialog } from '@/components/portal/PortalPayInvoiceDialog';
import { PortalReceiptDetailDialog } from '@/components/portal/PortalReceiptDetailDialog';
import { PortalRecordTable } from '@/components/portal/PortalRecordTable';
import { PortalStatusBadge } from '@/components/portal/PortalStatusBadge';
import { PortalSummaryCards } from '@/components/portal/PortalSummaryCards';
import { PortalSupportTicketCreateDialog } from '@/components/portal/PortalSupportTicketCreateDialog';
import { PortalSupportTicketDetailDialog } from '@/components/portal/PortalSupportTicketDetailDialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePortalAuth } from '@/contexts/portal-auth-context';
import {
    usePortalInvoices,
    usePortalOrders,
    usePortalReceipts,
    usePortalSummary,
    usePortalSupportTickets,
    usePublicBranding,
} from '@/hooks/usePortalQueries';
import { resolveApiAssetUrl } from '@/lib/api-assets';
import type {
    PortalInvoice,
    PortalInvoiceDetail,
    PortalOrder,
    PortalReceipt,
    PortalSupportTicket,
} from '@/types/portal';
import { formatDateTime } from '@/utils/formatters';
import { useQueryClient } from '@tanstack/react-query';
import { Building2, LogOut, Plus, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useNavigate } from 'react-router-dom';

type PortalTab = 'invoices' | 'orders' | 'receipts' | 'tickets';

function PortalCustomerWorkspace() {
    const { t } = useTranslation();
    const { account, logout, refresh } = usePortalAuth();
    const branding = usePublicBranding();
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const [tab, setTab] = useState<PortalTab>('invoices');
    const [search, setSearch] = useState('');
    const [invoiceUlid, setInvoiceUlid] = useState<string | null>(null);
    const [orderUlid, setOrderUlid] = useState<string | null>(null);
    const [receiptUlid, setReceiptUlid] = useState<string | null>(null);
    const [ticketUlid, setTicketUlid] = useState<string | null>(null);
    const [createTicketOpen, setCreateTicketOpen] = useState(false);
    const [payInvoice, setPayInvoice] = useState<PortalInvoiceDetail | null>(
        null,
    );
    const [refreshing, setRefreshing] = useState(false);

    const summary = usePortalSummary(account !== null);
    const invoices = usePortalInvoices({ search }, tab === 'invoices');
    const orders = usePortalOrders({ search }, tab === 'orders');
    const receipts = usePortalReceipts({ search }, tab === 'receipts');
    const tickets = usePortalSupportTickets({ search }, tab === 'tickets');
    const companyName =
        account?.company?.name ??
        branding.data?.companyName ??
        t('portal_ui.brand_fallback');
    const logoUrl = resolveApiAssetUrl(branding.data?.companyLogoUrl);
    const money = (value: string, currency: string): string =>
        formatPaymentAmount(value, currency);

    const reload = async (): Promise<void> => {
        setRefreshing(true);
        await refresh();
        await queryClient.invalidateQueries({ queryKey: ['portal'] });
        setRefreshing(false);
    };

    const signOut = async (): Promise<void> => {
        await logout();
        void navigate('/portal/login', { replace: true });
    };

    return (
        <div className="min-h-svh bg-background">
            <header className="border-b border-border bg-card">
                <div className="mx-auto flex w-full max-w-6xl flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div className="flex min-w-0 items-center gap-3">
                        {logoUrl ? (
                            <img
                                src={logoUrl}
                                alt={companyName}
                                className="size-8 rounded-md object-contain"
                            />
                        ) : (
                            <div className="flex size-8 items-center justify-center rounded-md bg-secondary">
                                <Building2 className="size-4 text-muted-foreground" />
                            </div>
                        )}
                        <div className="min-w-0">
                            <p className="truncate text-sm font-semibold">
                                {companyName}
                            </p>
                            <p className="truncate text-xs text-muted-foreground">
                                {t('portal_ui.dashboard.greeting', {
                                    name: account?.name ?? '',
                                })}
                            </p>
                        </div>
                    </div>
                    <div className="flex items-center gap-2">
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            disabled={refreshing}
                            onClick={() => void reload()}
                        >
                            <RefreshCw className="mr-1.5 size-4" />
                            {t('portal_ui.refresh')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => void signOut()}
                            data-testid="portal-logout"
                        >
                            <LogOut className="mr-1.5 size-4" />
                            {t('portal_ui.logout')}
                        </Button>
                    </div>
                </div>
            </header>

            <main className="mx-auto w-full max-w-6xl space-y-4 px-4 py-5">
                <div>
                    <h1 className="text-2xl font-semibold">
                        {t('portal_ui.dashboard.greeting', {
                            name: account?.name ?? '',
                        })}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t('portal_ui.dashboard.subtitle', {
                            company: companyName,
                        })}
                    </p>
                </div>

                {summary.isError ? (
                    <PageBanner
                        tone="destructive"
                        title={t('portal_ui.load_failed')}
                    />
                ) : null}

                {summary.isLoading ? (
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                        {[0, 1, 2, 3, 4].map((index) => (
                            <Skeleton key={index} className="h-28 w-full" />
                        ))}
                    </div>
                ) : null}

                {summary.data ? (
                    <>
                        <PortalSummaryCards summary={summary.data} />
                        {!summary.data.payment_gateway_available ? (
                            <PageBanner
                                tone="warning"
                                title={t(
                                    'portal_ui.dashboard.gateway_unavailable',
                                )}
                            />
                        ) : null}
                    </>
                ) : null}

                <Tabs
                    value={tab}
                    onValueChange={(next) => {
                        setTab(next as PortalTab);
                        setSearch('');
                    }}
                    className="space-y-3"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <TabsList>
                            <TabsTrigger value="invoices">
                                {t('portal_ui.dashboard.tab_invoices')}
                            </TabsTrigger>
                            <TabsTrigger value="orders">
                                {t('portal_ui.dashboard.tab_orders')}
                            </TabsTrigger>
                            <TabsTrigger value="receipts">
                                {t('portal_ui.dashboard.tab_receipts')}
                            </TabsTrigger>
                            <TabsTrigger value="tickets">
                                {t('portal_ui.dashboard.tab_tickets')}
                            </TabsTrigger>
                        </TabsList>
                        <Input
                            className="max-w-xs rounded-lg"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={t(
                                'portal_ui.accounts.search_placeholder',
                            )}
                            aria-label={t('common.search')}
                        />
                    </div>

                    <TabsContent value="invoices">
                        <PortalRecordTable<PortalInvoice>
                            rows={invoices.data ?? []}
                            isLoading={invoices.isLoading}
                            onView={(invoice) => setInvoiceUlid(invoice.ulid)}
                            getRowKey={(invoice) => invoice.ulid}
                            testId="portal-invoices"
                            columns={[
                                {
                                    key: 'number',
                                    header: t('portal_ui.invoice.number'),
                                    cell: (invoice) => (
                                        <div>
                                            <p className="font-medium">
                                                {invoice.invoice_number}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {invoice.invoice_date}
                                            </p>
                                        </div>
                                    ),
                                },
                                {
                                    key: 'due',
                                    header: t('portal_ui.invoice.due_date'),
                                    cell: (invoice) => invoice.due_date,
                                },
                                {
                                    key: 'status',
                                    header: t('portal_ui.invoice.status'),
                                    cell: (invoice) => (
                                        <PortalStatusBadge
                                            status={invoice.status}
                                        />
                                    ),
                                },
                                {
                                    key: 'outstanding',
                                    header: t('portal_ui.invoice.outstanding'),
                                    className: 'text-right tabular-nums',
                                    cell: (invoice) =>
                                        money(
                                            invoice.outstanding_amount,
                                            invoice.currency,
                                        ),
                                },
                            ]}
                        />
                    </TabsContent>

                    <TabsContent value="orders">
                        <PortalRecordTable<PortalOrder>
                            rows={orders.data ?? []}
                            isLoading={orders.isLoading}
                            onView={(order) => setOrderUlid(order.ulid)}
                            getRowKey={(order) => order.ulid}
                            testId="portal-orders"
                            columns={[
                                {
                                    key: 'number',
                                    header: t('portal_ui.order.number'),
                                    cell: (order) => (
                                        <div>
                                            <p className="font-medium">
                                                {order.order_number}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {order.order_date}
                                            </p>
                                        </div>
                                    ),
                                },
                                {
                                    key: 'expected',
                                    header: t(
                                        'portal_ui.order.expected_delivery',
                                    ),
                                    cell: (order) =>
                                        order.expected_delivery_date ?? '-',
                                },
                                {
                                    key: 'status',
                                    header: t('portal_ui.order.status'),
                                    cell: (order) => (
                                        <PortalStatusBadge
                                            status={order.status}
                                        />
                                    ),
                                },
                                {
                                    key: 'total',
                                    header: t('portal_ui.order.total'),
                                    className: 'text-right tabular-nums',
                                    cell: (order) =>
                                        money(
                                            order.grand_total,
                                            order.currency,
                                        ),
                                },
                            ]}
                        />
                    </TabsContent>

                    <TabsContent value="receipts">
                        <PortalRecordTable<PortalReceipt>
                            rows={receipts.data ?? []}
                            isLoading={receipts.isLoading}
                            onView={(receipt) => setReceiptUlid(receipt.ulid)}
                            getRowKey={(receipt) => receipt.ulid}
                            testId="portal-receipts"
                            columns={[
                                {
                                    key: 'number',
                                    header: t('portal_ui.receipt.number'),
                                    cell: (receipt) => (
                                        <div>
                                            <p className="font-medium">
                                                {receipt.receipt_number}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {receipt.receipt_date}
                                            </p>
                                        </div>
                                    ),
                                },
                                {
                                    key: 'method',
                                    header: t('portal_ui.receipt.method'),
                                    cell: (receipt) => receipt.payment_method,
                                },
                                {
                                    key: 'status',
                                    header: t('portal_ui.receipt.status'),
                                    cell: (receipt) => (
                                        <PortalStatusBadge
                                            status={receipt.status}
                                        />
                                    ),
                                },
                                {
                                    key: 'total',
                                    header: t('portal_ui.receipt.total'),
                                    className: 'text-right tabular-nums',
                                    cell: (receipt) =>
                                        money(
                                            receipt.total_amount,
                                            receipt.currency,
                                        ),
                                },
                            ]}
                        />
                    </TabsContent>

                    <TabsContent value="tickets" className="space-y-3">
                        <div className="flex justify-end">
                            <Button
                                type="button"
                                size="sm"
                                data-testid="portal-ticket-create-open"
                                onClick={() => setCreateTicketOpen(true)}
                            >
                                <Plus className="mr-1.5 size-4" />
                                {t('portal_ui.tickets.new_ticket')}
                            </Button>
                        </div>
                        <PortalRecordTable<PortalSupportTicket>
                            rows={tickets.data ?? []}
                            isLoading={tickets.isLoading}
                            onView={(ticket) => setTicketUlid(ticket.ulid)}
                            getRowKey={(ticket) => ticket.ulid}
                            testId="portal-tickets"
                            emptyLabel={t('portal_ui.tickets.empty')}
                            columns={[
                                {
                                    key: 'ticket',
                                    header: t('portal_ui.tickets.number'),
                                    cell: (ticket) => (
                                        <div>
                                            <p className="font-medium">
                                                {ticket.ticket_number}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {ticket.subject}
                                            </p>
                                        </div>
                                    ),
                                },
                                {
                                    key: 'category',
                                    header: t('portal_ui.tickets.category'),
                                    cell: (ticket) =>
                                        t(
                                            `portal_ui.tickets.category_${ticket.category}`,
                                        ),
                                },
                                {
                                    key: 'status',
                                    header: t('portal_ui.tickets.status'),
                                    cell: (ticket) => (
                                        <PortalStatusBadge
                                            status={ticket.status}
                                        />
                                    ),
                                },
                                {
                                    key: 'updated_at',
                                    header: t('portal_ui.tickets.updated_at'),
                                    className: 'text-right whitespace-nowrap',
                                    cell: (ticket) =>
                                        formatDateTime(ticket.updated_at, {
                                            fallback: '-',
                                        }),
                                },
                            ]}
                        />
                    </TabsContent>
                </Tabs>
            </main>

            <PortalInvoiceDetailDialog
                invoiceUlid={invoiceUlid}
                gatewayAvailable={
                    summary.data?.payment_gateway_available ?? false
                }
                onClose={() => setInvoiceUlid(null)}
                onPay={(invoice) => setPayInvoice(invoice)}
            />
            <PortalOrderDetailDialog
                orderUlid={orderUlid}
                onClose={() => setOrderUlid(null)}
            />
            <PortalReceiptDetailDialog
                receiptUlid={receiptUlid}
                onClose={() => setReceiptUlid(null)}
            />
            <PortalPayInvoiceDialog
                open={payInvoice !== null}
                invoice={payInvoice}
                onClose={() => setPayInvoice(null)}
            />
            <PortalSupportTicketCreateDialog
                open={createTicketOpen}
                onClose={() => setCreateTicketOpen(false)}
            />
            <PortalSupportTicketDetailDialog
                ticketUlid={ticketUlid}
                onClose={() => setTicketUlid(null)}
            />
        </div>
    );
}

export default function PortalCustomerPage() {
    const { t } = useTranslation();

    return (
        <>
            <Helmet>
                <title>{t('portal_ui.login.title')}</title>
            </Helmet>
            <PortalCustomerWorkspace />
        </>
    );
}

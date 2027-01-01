'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import {
    TicketPriorityBadge,
    TicketSlaBadge,
    TicketStatusBadge,
} from '@/components/support-tickets/SupportTicketBadges';
import { SupportTicketFormDialog } from '@/components/support-tickets/SupportTicketFormDialog';
import { SupportTicketThread } from '@/components/support-tickets/SupportTicketThread';
import type { TicketStatus } from '@/components/support-tickets/types';
import {
    useSupportTicketDetail,
    useSupportTicketMutations,
} from '@/components/support-tickets/useSupportTickets';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/utils/formatters';
import { ArrowLeft, Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useNavigate, useParams } from 'react-router-dom';

function DetailRow({
    label,
    value,
}: Readonly<{ label: string; value: string }>) {
    return (
        <div className="space-y-0.5">
            <div className="text-xs text-muted-foreground">{label}</div>
            <div className="text-sm font-medium text-foreground">{value}</div>
        </div>
    );
}

export default function SupportTicketDetailPage() {
    const { ulid } = useParams<{ ulid: string }>();
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const [editOpen, setEditOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);

    const detailQuery = useSupportTicketDetail(ulid);
    const { update, remove, transition, addComment } =
        useSupportTicketMutations();
    const ticket = detailQuery.data;
    const canManage = can('support_ticket.manage');

    const handleTransition = (status: TicketStatus) => {
        if (!ticket) return;
        transition.mutate({ ulid: ticket.ulid, status });
    };

    const handleDelete = () => {
        if (!ticket) return;
        remove.mutate(ticket.ulid, {
            onSuccess: () => {
                setDeleteOpen(false);
                void navigate('/support-tickets');
            },
        });
    };

    return (
        <>
            <Helmet>
                <title>
                    {ticket
                        ? `${ticket.ticket_number} — ${t('support_tickets.title')}`
                        : t('support_tickets.title')}
                </title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('support_tickets.title'),
                        href: '/support-tickets',
                    },
                    {
                        title: ticket?.ticket_number ?? '...',
                        href: ulid
                            ? `/support-tickets/${ulid}`
                            : '/support-tickets',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-1">
                    <div>
                        <Button asChild variant="ghost" size="sm">
                            <Link to="/support-tickets">
                                <ArrowLeft className="mr-1 size-4" />
                                {t('support_tickets.action.back')}
                            </Link>
                        </Button>
                    </div>

                    {detailQuery.isLoading ? (
                        <div className="space-y-3">
                            <Skeleton className="h-10 w-64" />
                            <Skeleton className="h-40 w-full" />
                        </div>
                    ) : null}

                    {detailQuery.isError ||
                    (!detailQuery.isLoading && !ticket) ? (
                        <PageBanner
                            tone="destructive"
                            title={t('support_tickets.detail.not_found')}
                        />
                    ) : null}

                    {ticket ? (
                        <>
                            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div className="space-y-2">
                                    <PageHeader
                                        title={`${ticket.ticket_number} — ${ticket.subject}`}
                                        description={t(
                                            `support_tickets.category.${ticket.category}`,
                                        )}
                                    />
                                    <div className="flex flex-wrap items-center gap-2">
                                        <TicketStatusBadge
                                            status={ticket.status}
                                        />
                                        <TicketPriorityBadge
                                            priority={ticket.priority}
                                        />
                                        <TicketSlaBadge
                                            slaState={ticket.sla_state}
                                        />
                                    </div>
                                </div>
                                {canManage ? (
                                    <div className="flex flex-wrap items-center gap-2">
                                        {ticket.status !== 'closed' ? (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setEditOpen(true)
                                                }
                                            >
                                                <Pencil className="mr-1 size-4" />
                                                {t(
                                                    'support_tickets.action.edit',
                                                )}
                                            </Button>
                                        ) : null}
                                        {ticket.status === 'open' ? (
                                            <Button
                                                variant="destructive"
                                                size="sm"
                                                onClick={() =>
                                                    setDeleteOpen(true)
                                                }
                                            >
                                                <Trash2 className="mr-1 size-4" />
                                                {t(
                                                    'support_tickets.action.delete',
                                                )}
                                            </Button>
                                        ) : null}
                                    </div>
                                ) : null}
                            </div>

                            {ticket.status === 'closed' ? (
                                <PageBanner
                                    tone="info"
                                    title={t(
                                        'support_tickets.detail.closed_notice',
                                    )}
                                />
                            ) : null}

                            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                                <div className="space-y-4 lg:col-span-2">
                                    <Card>
                                        <CardHeader className="pb-2">
                                            <CardTitle className="text-base">
                                                {t(
                                                    'support_tickets.detail.description',
                                                )}
                                            </CardTitle>
                                        </CardHeader>
                                        <CardContent>
                                            <p className="text-sm whitespace-pre-wrap text-foreground">
                                                {ticket.description}
                                            </p>
                                        </CardContent>
                                    </Card>

                                    <SupportTicketThread
                                        comments={ticket.comments ?? []}
                                        canReply={canManage}
                                        isClosed={ticket.status === 'closed'}
                                        isSubmitting={addComment.isPending}
                                        onSubmitComment={(payload) =>
                                            addComment.mutateAsync({
                                                ulid: ticket.ulid,
                                                ...payload,
                                            })
                                        }
                                    />
                                </div>

                                <div className="space-y-4">
                                    {canManage &&
                                    ticket.allowed_transitions.length > 0 ? (
                                        <Card>
                                            <CardHeader className="pb-2">
                                                <CardTitle className="text-base">
                                                    {t(
                                                        'support_tickets.detail.transitions',
                                                    )}
                                                </CardTitle>
                                            </CardHeader>
                                            <CardContent className="flex flex-wrap gap-2">
                                                {ticket.allowed_transitions.map(
                                                    (nextStatus) => (
                                                        <Button
                                                            key={nextStatus}
                                                            size="sm"
                                                            variant="outline"
                                                            disabled={
                                                                transition.isPending
                                                            }
                                                            onClick={() =>
                                                                handleTransition(
                                                                    nextStatus,
                                                                )
                                                            }
                                                        >
                                                            {t(
                                                                'support_tickets.action.transition',
                                                                {
                                                                    status: t(
                                                                        `support_tickets.status.${nextStatus}`,
                                                                    ),
                                                                },
                                                            )}
                                                        </Button>
                                                    ),
                                                )}
                                            </CardContent>
                                        </Card>
                                    ) : null}

                                    <Card>
                                        <CardHeader className="pb-2">
                                            <CardTitle className="text-base">
                                                {t(
                                                    'support_tickets.detail.metadata',
                                                )}
                                            </CardTitle>
                                        </CardHeader>
                                        <CardContent className="space-y-3">
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.column.customer',
                                                )}
                                                value={
                                                    ticket.customer?.name ?? '—'
                                                }
                                            />
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.column.assignee',
                                                )}
                                                value={
                                                    ticket.assignee?.name ??
                                                    t(
                                                        'support_tickets.detail.unassigned',
                                                    )
                                                }
                                            />
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.detail.invoice',
                                                )}
                                                value={
                                                    ticket.customer_invoice
                                                        ?.invoice_number ?? '—'
                                                }
                                            />
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.detail.sales_order',
                                                )}
                                                value={
                                                    ticket.sales_order
                                                        ?.order_number ?? '—'
                                                }
                                            />
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.detail.created_at',
                                                )}
                                                value={
                                                    ticket.created_at
                                                        ? formatDateTime(
                                                              ticket.created_at,
                                                          )
                                                        : '—'
                                                }
                                            />
                                        </CardContent>
                                    </Card>

                                    <Card>
                                        <CardHeader className="pb-2">
                                            <CardTitle className="text-base">
                                                {t(
                                                    'support_tickets.detail.sla_section',
                                                )}
                                            </CardTitle>
                                        </CardHeader>
                                        <CardContent className="space-y-3">
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.detail.first_response_due',
                                                )}
                                                value={formatDateTime(
                                                    ticket.first_response_due_at,
                                                )}
                                            />
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.detail.first_responded_at',
                                                )}
                                                value={
                                                    ticket.first_responded_at
                                                        ? formatDateTime(
                                                              ticket.first_responded_at,
                                                          )
                                                        : '—'
                                                }
                                            />
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.detail.resolution_due',
                                                )}
                                                value={formatDateTime(
                                                    ticket.resolution_due_at,
                                                )}
                                            />
                                            <DetailRow
                                                label={t(
                                                    'support_tickets.detail.resolved_at',
                                                )}
                                                value={
                                                    ticket.resolved_at
                                                        ? formatDateTime(
                                                              ticket.resolved_at,
                                                          )
                                                        : '—'
                                                }
                                            />
                                        </CardContent>
                                    </Card>
                                </div>
                            </div>
                        </>
                    ) : null}
                </div>
            </AppLayout>

            {editOpen && ticket ? (
                <SupportTicketFormDialog
                    key={ticket.ulid}
                    ticket={ticket}
                    isSaving={update.isPending}
                    onClose={() => setEditOpen(false)}
                    onSubmit={(payload) =>
                        update.mutateAsync({ ulid: ticket.ulid, payload })
                    }
                />
            ) : null}

            <DeleteConfirmationDialog
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                item={ticket ?? null}
                onConfirm={handleDelete}
                isLoading={remove.isPending}
                title={t('support_tickets.delete.title')}
                getDeleteMessage={(item) =>
                    t('support_tickets.delete.confirm_message', {
                        number: item.ticket_number,
                    })
                }
            />
        </>
    );
}

'use client';

import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link } from 'react-router-dom';

import { DataTablePagination } from '@/components/common/DataTablePagination';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageHeader } from '@/components/common/PageHeader';
import {
    MarketplaceConnectionFormDialog,
    MarketplaceRowActionsMenu,
    toMarketplaceConnectionPayload,
    type MarketplaceConnectionFormValues,
    type MarketplaceRowAction,
} from '@/components/marketplace/MarketplaceConnectionFormDialog';
import {
    formatSafetyBufferQty,
    MARKETPLACE_PROVIDERS,
    providerLabelKey,
    type MarketplaceConnection,
} from '@/components/marketplace/marketplace-helpers';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudFilters } from '@/hooks/useCrudFilters';
import {
    useDeleteMarketplaceConnection,
    useMarketplaceConnections,
    useSaveMarketplaceConnection,
    useTestMarketplaceConnection,
} from '@/hooks/useMarketplace';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/utils/formatters';

export default function MarketplaceConnectionsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<MarketplaceConnection | null>(null);
    const [deleting, setDeleting] = useState<MarketplaceConnection | null>(
        null,
    );

    const {
        filters,
        pagination,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
    } = useCrudFilters({
        initialFilters: { search: '', provider: '', is_active: '' },
    });

    const connectionsQuery = useMarketplaceConnections({
        page: pagination.page,
        per_page: pagination.per_page,
        q: String(filters.search ?? '') || undefined,
        provider: String(filters.provider ?? '') || undefined,
        is_active: String(filters.is_active ?? '') || undefined,
    });

    const saveMutation = useSaveMarketplaceConnection(() => {
        setFormOpen(false);
        setEditing(null);
    });
    const deleteMutation = useDeleteMarketplaceConnection(() =>
        setDeleting(null),
    );
    const testConnection = useTestMarketplaceConnection();

    const canCreate = can('marketplace_connection.create');
    const canEdit = can('marketplace_connection.edit');
    const canDelete = can('marketplace_connection.delete');
    const canTest = canEdit;
    const hasRowActions = canEdit || canDelete || canTest;

    const connections = connectionsQuery.data?.data ?? [];
    const meta = connectionsQuery.data?.meta ?? {
        current_page: pagination.page,
        per_page: pagination.per_page,
        total: 0,
        last_page: 1,
        from: 0,
        to: 0,
    };

    const pageTitle = t('page.marketplace_connections.title');

    const tablePagination = {
        page: meta.current_page,
        per_page: meta.per_page,
        total: meta.total,
        last_page: meta.last_page,
        from: meta.from ?? 0,
        to: meta.to ?? 0,
    };

    let tableStateMessage: string | null = null;

    if (connectionsQuery.isLoading) {
        tableStateMessage = t('common.loading');
    } else if (connectionsQuery.isError) {
        tableStateMessage = t('page.marketplace_connections.load_failed');
    } else if (connections.length === 0) {
        tableStateMessage = t('page.marketplace_connections.empty');
    }

    const openCreate = () => {
        setEditing(null);
        setFormOpen(true);
    };

    const openEdit = (connection: MarketplaceConnection) => {
        setEditing(connection);
        setFormOpen(true);
    };

    const buildRowActions = (
        connection: MarketplaceConnection,
    ): MarketplaceRowAction[] => {
        const actions: MarketplaceRowAction[] = [
            {
                key: 'detail',
                label: t('page.marketplace_connections.detail'),
                to: `/marketplace/connections/${connection.ulid}`,
            },
        ];

        if (canEdit) {
            actions.push({
                key: 'edit',
                label: t('page.marketplace_connections.edit'),
                onClick: () => openEdit(connection),
            });
        }

        if (canTest) {
            actions.push({
                key: 'test',
                label: t('page.marketplace_connections.test_connection'),
                onClick: () => testConnection.mutate(connection.ulid),
            });
        }

        if (canDelete) {
            actions.push({
                key: 'delete',
                label: t('page.marketplace_connections.delete'),
                onClick: () => setDeleting(connection),
                destructive: true,
            });
        }

        return actions;
    };

    const renderActions = (connection: MarketplaceConnection) => (
        <MarketplaceRowActionsMenu
            actions={buildRowActions(connection)}
            actionsLabel={t('page.marketplace_connections.actions')}
        />
    );

    const handleSubmit = (values: MarketplaceConnectionFormValues) => {
        saveMutation.mutate({
            ulid: editing?.ulid,
            payload: toMarketplaceConnectionPayload(values, !editing),
        });
    };

    const providerFilter = String(filters.provider ?? '');
    const statusFilter = String(filters.is_active ?? '');

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.marketplace'), href: '#' },
                    {
                        title: pageTitle,
                        href: '/marketplace/connections',
                    },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t(
                            'page.marketplace_connections.description',
                        )}
                    />

                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <Input
                                value={String(filters.search ?? '')}
                                onChange={(event) =>
                                    handleSearchChange(event.target.value)
                                }
                                placeholder={t(
                                    'page.marketplace_connections.search_placeholder',
                                )}
                                aria-label={t(
                                    'page.marketplace_connections.search_placeholder',
                                )}
                                className="max-w-sm rounded-lg"
                            />
                            <Select
                                value={providerFilter || 'all'}
                                onValueChange={(value) =>
                                    handleFilterChange({
                                        provider: value === 'all' ? '' : value,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-44"
                                    aria-label={t(
                                        'page.marketplace_connections.filter_provider',
                                    )}
                                >
                                    <span className="flex-1 truncate text-left">
                                        {providerFilter === ''
                                            ? t(
                                                  'page.marketplace_connections.filter_all_providers',
                                              )
                                            : t(
                                                  providerLabelKey(
                                                      providerFilter,
                                                  ),
                                              )}
                                    </span>
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        {t(
                                            'page.marketplace_connections.filter_all_providers',
                                        )}
                                    </SelectItem>
                                    {MARKETPLACE_PROVIDERS.map((provider) => (
                                        <SelectItem
                                            key={provider}
                                            value={provider}
                                        >
                                            {t(providerLabelKey(provider))}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Select
                                value={statusFilter || 'all'}
                                onValueChange={(value) =>
                                    handleFilterChange({
                                        is_active: value === 'all' ? '' : value,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-40"
                                    aria-label={t(
                                        'page.marketplace_connections.filter_status',
                                    )}
                                >
                                    <span className="flex-1 truncate text-left">
                                        {statusFilter === ''
                                            ? t(
                                                  'page.marketplace_connections.filter_all_statuses',
                                              )
                                            : statusFilter === '1'
                                              ? t(
                                                    'page.marketplace_connections.status_active',
                                                )
                                              : t(
                                                    'page.marketplace_connections.status_inactive',
                                                )}
                                    </span>
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        {t(
                                            'page.marketplace_connections.filter_all_statuses',
                                        )}
                                    </SelectItem>
                                    <SelectItem value="1">
                                        {t(
                                            'page.marketplace_connections.status_active',
                                        )}
                                    </SelectItem>
                                    <SelectItem value="0">
                                        {t(
                                            'page.marketplace_connections.status_inactive',
                                        )}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        {canCreate && (
                            <Button onClick={openCreate}>
                                {t('page.marketplace_connections.add')}
                            </Button>
                        )}
                    </div>

                    <div className="hidden rounded-xl bg-card md:block">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t(
                                            'page.marketplace_connections.column_name',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'page.marketplace_connections.column_provider',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'page.marketplace_connections.column_status',
                                        )}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'page.marketplace_connections.column_safety_buffer',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'page.marketplace_connections.column_last_synced',
                                        )}
                                    </TableHead>
                                    {hasRowActions && (
                                        <TableHead className="sticky right-0 bg-card text-right">
                                            {t(
                                                'page.marketplace_connections.column_actions',
                                            )}
                                        </TableHead>
                                    )}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {tableStateMessage !== null ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={hasRowActions ? 6 : 5}
                                            className="py-8 text-center text-sm text-muted-foreground"
                                        >
                                            {tableStateMessage}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    connections.map((connection) => (
                                        <TableRow key={connection.ulid}>
                                            <TableCell>
                                                <div className="space-y-0.5">
                                                    <Link
                                                        to={`/marketplace/connections/${connection.ulid}`}
                                                        className="font-medium hover:underline"
                                                    >
                                                        {connection.name}
                                                    </Link>
                                                    <p className="text-xs text-muted-foreground">
                                                        {connection.branch
                                                            ?.name ??
                                                            connection.company
                                                                ?.name ??
                                                            t(
                                                                'page.marketplace_connections.not_set',
                                                            )}
                                                    </p>
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <Badge variant="outline">
                                                    {t(
                                                        providerLabelKey(
                                                            connection.provider,
                                                        ),
                                                    )}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant={
                                                        connection.is_active
                                                            ? 'success'
                                                            : 'secondary'
                                                    }
                                                >
                                                    {connection.is_active
                                                        ? t(
                                                              'page.marketplace_connections.status_active',
                                                          )
                                                        : t(
                                                              'page.marketplace_connections.status_inactive',
                                                          )}
                                                </Badge>
                                            </TableCell>
                                            <TableCell
                                                className="text-right tabular-nums"
                                                data-testid="connection-safety-buffer"
                                            >
                                                {formatSafetyBufferQty(
                                                    connection.safety_buffer_qty,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-muted-foreground tabular-nums">
                                                {connection.last_synced_at
                                                    ? formatDateTime(
                                                          connection.last_synced_at,
                                                      )
                                                    : t(
                                                          'page.marketplace_connections.never_synced',
                                                      )}
                                            </TableCell>
                                            {hasRowActions && (
                                                <TableCell className="sticky right-0 bg-card text-right">
                                                    {renderActions(connection)}
                                                </TableCell>
                                            )}
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </div>

                    <div
                        className="grid gap-2 md:hidden"
                        data-testid="marketplace-connection-cards"
                    >
                        {tableStateMessage !== null ? (
                            <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                {tableStateMessage}
                            </div>
                        ) : (
                            connections.map((connection) => (
                                <article
                                    key={connection.ulid}
                                    className="min-w-0 rounded-xl bg-card p-4"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0 flex-1 space-y-0.5">
                                            <Link
                                                to={`/marketplace/connections/${connection.ulid}`}
                                                className="block truncate font-medium hover:underline"
                                            >
                                                {connection.name}
                                            </Link>
                                            <p className="truncate text-xs text-muted-foreground">
                                                {connection.branch?.name ??
                                                    connection.company?.name ??
                                                    t(
                                                        'page.marketplace_connections.not_set',
                                                    )}
                                            </p>
                                        </div>
                                        {hasRowActions && (
                                            <div className="shrink-0">
                                                {renderActions(connection)}
                                            </div>
                                        )}
                                    </div>
                                    <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                        <Badge variant="outline">
                                            {t(
                                                providerLabelKey(
                                                    connection.provider,
                                                ),
                                            )}
                                        </Badge>
                                        <Badge
                                            variant={
                                                connection.is_active
                                                    ? 'success'
                                                    : 'secondary'
                                            }
                                        >
                                            {connection.is_active
                                                ? t(
                                                      'page.marketplace_connections.status_active',
                                                  )
                                                : t(
                                                      'page.marketplace_connections.status_inactive',
                                                  )}
                                        </Badge>
                                    </div>
                                    <div className="mt-3 space-y-1">
                                        <dl className="flex items-baseline justify-between gap-3 text-xs">
                                            <dt className="shrink-0 text-muted-foreground">
                                                {t(
                                                    'page.marketplace_connections.safety_buffer_label',
                                                )}
                                            </dt>
                                            <dd
                                                className="min-w-0 truncate text-right tabular-nums"
                                                data-testid="connection-safety-buffer-mobile"
                                            >
                                                {formatSafetyBufferQty(
                                                    connection.safety_buffer_qty,
                                                )}
                                            </dd>
                                        </dl>
                                        <dl className="flex items-baseline justify-between gap-3 text-xs">
                                            <dt className="shrink-0 text-muted-foreground">
                                                {t(
                                                    'page.marketplace_connections.last_synced_label',
                                                )}
                                            </dt>
                                            <dd className="min-w-0 truncate text-right text-muted-foreground tabular-nums">
                                                {connection.last_synced_at
                                                    ? formatDateTime(
                                                          connection.last_synced_at,
                                                      )
                                                    : t(
                                                          'page.marketplace_connections.never_synced',
                                                      )}
                                            </dd>
                                        </dl>
                                    </div>
                                </article>
                            ))
                        )}
                    </div>

                    <DataTablePagination
                        pagination={tablePagination}
                        onPageChange={handlePageChange}
                        onPageSizeChange={handlePageSizeChange}
                        disabled={connectionsQuery.isLoading}
                    />
                </div>
            </AppLayout>

            <MarketplaceConnectionFormDialog
                open={formOpen}
                onOpenChange={(open) => {
                    setFormOpen(open);
                    if (!open) {
                        setEditing(null);
                    }
                }}
                entity={editing}
                isLoading={saveMutation.isPending}
                isTesting={testConnection.isPending}
                onSubmit={handleSubmit}
                onTestConnection={(connection) =>
                    testConnection.mutate(connection.ulid)
                }
            />

            <DeleteConfirmationDialog<MarketplaceConnection>
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                item={deleting}
                title={t('page.marketplace_connections.delete_title')}
                isLoading={deleteMutation.isPending}
                onConfirm={() =>
                    deleting && deleteMutation.mutate(deleting.ulid)
                }
                getDeleteMessage={(connection) =>
                    t('page.marketplace_connections.delete_message', {
                        name: connection.name,
                    })
                }
            />
        </>
    );
}

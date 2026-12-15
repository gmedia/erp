'use client';

import { MoreHorizontal } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link } from 'react-router-dom';

import { DataTablePagination } from '@/components/common/DataTablePagination';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageHeader } from '@/components/common/PageHeader';
import {
    MarketplaceConnectionFormDialog,
    toMarketplaceConnectionPayload,
    type MarketplaceConnectionFormValues,
} from '@/components/marketplace/MarketplaceConnectionFormDialog';
import {
    MARKETPLACE_PROVIDERS,
    providerLabelKey,
    type MarketplaceConnection,
} from '@/components/marketplace/marketplace-helpers';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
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

    const openCreate = () => {
        setEditing(null);
        setFormOpen(true);
    };

    const openEdit = (connection: MarketplaceConnection) => {
        setEditing(connection);
        setFormOpen(true);
    };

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
                <div className="flex w-full min-w-0 flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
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

                    <div className="rounded-xl bg-card">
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
                                {connectionsQuery.isLoading ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={hasRowActions ? 5 : 4}
                                            className="py-8 text-center text-sm text-muted-foreground"
                                        >
                                            {t('common.loading')}
                                        </TableCell>
                                    </TableRow>
                                ) : connectionsQuery.isError ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={hasRowActions ? 5 : 4}
                                            className="py-8 text-center text-sm text-muted-foreground"
                                        >
                                            {t(
                                                'page.marketplace_connections.load_failed',
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ) : connections.length === 0 ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={hasRowActions ? 5 : 4}
                                            className="py-8 text-center text-sm text-muted-foreground"
                                        >
                                            {t(
                                                'page.marketplace_connections.empty',
                                            )}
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
                                                    <DropdownMenu>
                                                        <DropdownMenuTrigger
                                                            asChild
                                                        >
                                                            <Button
                                                                variant="ghost"
                                                                size="icon"
                                                                aria-label={t(
                                                                    'page.marketplace_connections.actions',
                                                                )}
                                                            >
                                                                <MoreHorizontal className="size-4" />
                                                            </Button>
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent align="end">
                                                            <DropdownMenuLabel>
                                                                {t(
                                                                    'page.marketplace_connections.actions',
                                                                )}
                                                            </DropdownMenuLabel>
                                                            <DropdownMenuItem
                                                                asChild
                                                            >
                                                                <Link
                                                                    to={`/marketplace/connections/${connection.ulid}`}
                                                                >
                                                                    {t(
                                                                        'page.marketplace_connections.detail',
                                                                    )}
                                                                </Link>
                                                            </DropdownMenuItem>
                                                            {canEdit && (
                                                                <DropdownMenuItem
                                                                    onClick={() =>
                                                                        openEdit(
                                                                            connection,
                                                                        )
                                                                    }
                                                                >
                                                                    {t(
                                                                        'page.marketplace_connections.edit',
                                                                    )}
                                                                </DropdownMenuItem>
                                                            )}
                                                            {canTest && (
                                                                <DropdownMenuItem
                                                                    onClick={() =>
                                                                        testConnection.mutate(
                                                                            connection.ulid,
                                                                        )
                                                                    }
                                                                >
                                                                    {t(
                                                                        'page.marketplace_connections.test_connection',
                                                                    )}
                                                                </DropdownMenuItem>
                                                            )}
                                                            {canDelete && (
                                                                <DropdownMenuItem
                                                                    className="text-destructive-foreground focus:text-destructive-foreground"
                                                                    onClick={() =>
                                                                        setDeleting(
                                                                            connection,
                                                                        )
                                                                    }
                                                                >
                                                                    {t(
                                                                        'page.marketplace_connections.delete',
                                                                    )}
                                                                </DropdownMenuItem>
                                                            )}
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                </TableCell>
                                            )}
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </div>

                    <DataTablePagination
                        pagination={{
                            page: meta.current_page,
                            per_page: meta.per_page,
                            total: meta.total,
                            last_page: meta.last_page,
                            from: meta.from ?? 0,
                            to: meta.to ?? 0,
                        }}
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

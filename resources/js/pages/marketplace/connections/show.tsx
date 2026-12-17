'use client';

import { useEffect, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useNavigate, useParams } from 'react-router-dom';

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
    MarketplaceProductMappingFormDialog,
    toMarketplaceProductMappingPayload,
    type MarketplaceProductMappingFormValues,
} from '@/components/marketplace/MarketplaceProductMappingFormDialog';
import {
    directionLabelKey,
    entityTypeLabelKey,
    formatSafetyBufferQty,
    MARKETPLACE_DIRECTIONS,
    MARKETPLACE_ENTITY_TYPES,
    MARKETPLACE_SYNC_STATUSES,
    providerLabelKey,
    syncStatusLabelKey,
    type MarketplaceProductMapping,
    type MarketplaceSyncKind,
    type MarketplaceSyncLog,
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
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useDeleteMarketplaceConnection,
    useDeleteMarketplaceProductMapping,
    useMarketplaceConnection,
    useMarketplaceProductMappings,
    useMarketplaceSyncLogs,
    useSaveMarketplaceConnection,
    useSaveMarketplaceProductMapping,
    useTestMarketplaceConnection,
    useTriggerMarketplaceSync,
} from '@/hooks/useMarketplace';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/utils/formatters';

function statusBadgeVariant(
    status: string,
): 'success' | 'warning' | 'destructive-soft' | 'outline' {
    if (status === 'success') {
        return 'success';
    }

    if (status === 'failed') {
        return 'destructive-soft';
    }

    if (status === 'pending') {
        return 'warning';
    }

    return 'outline';
}

export default function MarketplaceConnectionDetailPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const params = useParams<{ ulid: string }>();
    const ulid = params.ulid ?? null;

    const [activeTab, setActiveTab] = useState('mappings');

    const [connectionFormOpen, setConnectionFormOpen] = useState(false);
    const [connectionDeleteOpen, setConnectionDeleteOpen] = useState(false);

    const [mappingPage, setMappingPage] = useState(1);
    const [mappingPerPage, setMappingPerPage] = useState(15);
    const [mappingSearchInput, setMappingSearchInput] = useState('');
    const [mappingSearch, setMappingSearch] = useState('');

    const [mappingFormOpen, setMappingFormOpen] = useState(false);
    const [editingMapping, setEditingMapping] =
        useState<MarketplaceProductMapping | null>(null);
    const [deletingMapping, setDeletingMapping] =
        useState<MarketplaceProductMapping | null>(null);

    const [logPage, setLogPage] = useState(1);
    const [logPerPage, setLogPerPage] = useState(15);
    const [logDirection, setLogDirection] = useState('');
    const [logStatus, setLogStatus] = useState('');
    const [logEntityType, setLogEntityType] = useState('');

    const connectionQuery = useMarketplaceConnection(ulid);
    const connection = connectionQuery.data;

    const mappingsQuery = useMarketplaceProductMappings(ulid, {
        page: mappingPage,
        per_page: mappingPerPage,
        q: mappingSearch || undefined,
    });

    const logsQuery = useMarketplaceSyncLogs(ulid, {
        page: logPage,
        per_page: logPerPage,
        direction: logDirection || undefined,
        status: logStatus || undefined,
        entity_type: logEntityType || undefined,
    });

    const saveConnection = useSaveMarketplaceConnection(() =>
        setConnectionFormOpen(false),
    );
    const deleteConnection = useDeleteMarketplaceConnection(() =>
        navigate('/marketplace/connections'),
    );
    const testConnection = useTestMarketplaceConnection();
    const saveMapping = useSaveMarketplaceProductMapping(ulid ?? '', () => {
        setMappingFormOpen(false);
        setEditingMapping(null);
    });
    const deleteMapping = useDeleteMarketplaceProductMapping(ulid ?? '', () =>
        setDeletingMapping(null),
    );
    const triggerSync = useTriggerMarketplaceSync(ulid ?? '');

    useEffect(() => {
        if (!ulid) {
            return;
        }
        setMappingPage(1);
        setMappingSearch('');
        setMappingSearchInput('');
        setLogPage(1);
        setLogDirection('');
        setLogStatus('');
        setLogEntityType('');
    }, [ulid]);

    const canCreate = can('marketplace_connection.create');
    const canEdit = can('marketplace_connection.edit');
    const canDelete = can('marketplace_connection.delete');
    const canSync = can('marketplace_connection.sync');

    if (!ulid || connectionQuery.isLoading) {
        return (
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.marketplace'), href: '#' },
                    {
                        title: t('page.marketplace_connections.title'),
                        href: '/marketplace/connections',
                    },
                ]}
            >
                <div className="p-4 text-sm text-muted-foreground">
                    {t('common.loading')}
                </div>
            </AppLayout>
        );
    }

    if (!connection) {
        return (
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.marketplace'), href: '#' },
                    {
                        title: t('page.marketplace_connections.title'),
                        href: '/marketplace/connections',
                    },
                ]}
            >
                <div className="flex flex-col items-start gap-3 p-4">
                    <p className="text-sm text-muted-foreground">
                        {t('page.marketplace_connections.not_found')}
                    </p>
                    <Button asChild variant="secondary">
                        <Link to="/marketplace/connections">
                            {t('page.marketplace_connections.back')}
                        </Link>
                    </Button>
                </div>
            </AppLayout>
        );
    }

    const mappings = mappingsQuery.data?.data ?? [];
    const mappingMeta = mappingsQuery.data?.meta ?? {
        current_page: mappingPage,
        per_page: mappingPerPage,
        total: 0,
        last_page: 1,
        from: 0,
        to: 0,
    };
    const logs = logsQuery.data?.data ?? [];
    const logMeta = logsQuery.data?.meta ?? {
        current_page: logPage,
        per_page: logPerPage,
        total: 0,
        last_page: 1,
        from: 0,
        to: 0,
    };
    const mappingHasActions = canEdit || canDelete;
    const pageTitle = connection.name;
    const inheritedBufferLabel = t(
        'page.marketplace_connections.safety_buffer_inherited',
        {
            value: formatSafetyBufferQty(connection.safety_buffer_qty),
        },
    );

    const syncKinds: Array<{ kind: MarketplaceSyncKind; label: string }> = [
        {
            kind: 'stock',
            label: t('page.marketplace_connections.sync_stock'),
        },
        {
            kind: 'prices',
            label: t('page.marketplace_connections.sync_prices'),
        },
        {
            kind: 'orders',
            label: t('page.marketplace_connections.sync_orders'),
        },
    ];

    const handleConnectionSubmit = (
        values: MarketplaceConnectionFormValues,
    ) => {
        saveConnection.mutate({
            ulid: connection.ulid,
            payload: toMarketplaceConnectionPayload(values, false),
        });
    };

    const handleMappingSubmit = (
        values: MarketplaceProductMappingFormValues,
    ) => {
        saveMapping.mutate({
            mappingUlid: editingMapping?.ulid,
            payload: toMarketplaceProductMappingPayload(values),
        });
    };

    const applyMappingSearch = () => {
        setMappingPage(1);
        setMappingSearch(mappingSearchInput.trim());
    };

    const renderMappingActions = (mapping: MarketplaceProductMapping) => {
        const actions: MarketplaceRowAction[] = [];

        if (canEdit) {
            actions.push({
                key: 'edit',
                label: t('page.marketplace_connections.edit'),
                onClick: () => {
                    setEditingMapping(mapping);
                    setMappingFormOpen(true);
                },
            });
        }

        if (canDelete) {
            actions.push({
                key: 'delete',
                label: t('page.marketplace_connections.delete'),
                onClick: () => setDeletingMapping(mapping),
                destructive: true,
            });
        }

        return (
            <MarketplaceRowActionsMenu
                actions={actions}
                actionsLabel={t('page.marketplace_connections.actions')}
            />
        );
    };

    const renderMappingBuffer = (mapping: MarketplaceProductMapping) =>
        mapping.safety_buffer_qty === null ? (
            <span className="text-muted-foreground">
                {inheritedBufferLabel}
            </span>
        ) : (
            formatSafetyBufferQty(mapping.safety_buffer_qty)
        );

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.marketplace'), href: '#' },
                    {
                        title: t('page.marketplace_connections.title'),
                        href: '/marketplace/connections',
                    },
                    {
                        title: connection.name,
                        href: `/marketplace/connections/${connection.ulid}`,
                    },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t(
                            'page.marketplace_connections.detail_description',
                        )}
                        meta={
                            <div className="flex flex-wrap items-center gap-2">
                                <Badge variant="outline">
                                    {t(providerLabelKey(connection.provider))}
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
                                <Badge
                                    variant={
                                        connection.has_credentials
                                            ? 'success'
                                            : 'outline'
                                    }
                                >
                                    {connection.has_credentials
                                        ? t(
                                              'page.marketplace_connections.credentials_configured',
                                          )
                                        : t(
                                              'page.marketplace_connections.credentials_missing',
                                          )}
                                </Badge>
                                <Badge
                                    variant={
                                        connection.has_webhook_secret
                                            ? 'success'
                                            : 'outline'
                                    }
                                >
                                    {connection.has_webhook_secret
                                        ? t(
                                              'page.marketplace_connections.webhook_secret_configured',
                                          )
                                        : t(
                                              'page.marketplace_connections.webhook_secret_missing',
                                          )}
                                </Badge>
                                <span className="text-xs text-muted-foreground">
                                    {t(
                                        'page.marketplace_connections.safety_buffer_label',
                                    )}
                                    :{' '}
                                    <span
                                        className="font-medium text-foreground tabular-nums"
                                        data-testid="connection-detail-safety-buffer"
                                    >
                                        {formatSafetyBufferQty(
                                            connection.safety_buffer_qty,
                                        )}
                                    </span>
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {t(
                                        'page.marketplace_connections.last_synced_label',
                                    )}
                                    :{' '}
                                    {connection.last_synced_at
                                        ? formatDateTime(
                                              connection.last_synced_at,
                                          )
                                        : t(
                                              'page.marketplace_connections.never_synced',
                                          )}
                                </span>
                            </div>
                        }
                        actions={
                            <div className="flex flex-wrap items-center gap-2">
                                {canEdit && (
                                    <Button
                                        variant="secondary"
                                        onClick={() =>
                                            setConnectionFormOpen(true)
                                        }
                                    >
                                        {t('page.marketplace_connections.edit')}
                                    </Button>
                                )}
                                {canEdit && (
                                    <Button
                                        variant="secondary"
                                        disabled={testConnection.isPending}
                                        onClick={() =>
                                            testConnection.mutate(
                                                connection.ulid,
                                            )
                                        }
                                    >
                                        {t(
                                            'page.marketplace_connections.test_connection',
                                        )}
                                    </Button>
                                )}
                                {canSync &&
                                    syncKinds.map(({ kind, label }) => (
                                        <Button
                                            key={kind}
                                            variant="secondary"
                                            disabled={
                                                triggerSync.isPending &&
                                                triggerSync.variables === kind
                                            }
                                            onClick={() =>
                                                triggerSync.mutate(kind)
                                            }
                                        >
                                            {triggerSync.isPending &&
                                            triggerSync.variables === kind
                                                ? t(
                                                      'page.marketplace_connections.syncing',
                                                  )
                                                : label}
                                        </Button>
                                    ))}
                                {canDelete && (
                                    <Button
                                        variant="destructive-soft"
                                        onClick={() =>
                                            setConnectionDeleteOpen(true)
                                        }
                                    >
                                        {t(
                                            'page.marketplace_connections.delete',
                                        )}
                                    </Button>
                                )}
                            </div>
                        }
                    />

                    <Tabs value={activeTab} onValueChange={setActiveTab}>
                        <TabsList>
                            <TabsTrigger value="mappings">
                                {t('page.marketplace_connections.tab_mappings')}
                            </TabsTrigger>
                            <TabsTrigger value="sync_logs">
                                {t(
                                    'page.marketplace_connections.tab_sync_logs',
                                )}
                            </TabsTrigger>
                        </TabsList>

                        <TabsContent value="mappings">
                            <div className="flex flex-col gap-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Input
                                        value={mappingSearchInput}
                                        onChange={(event) =>
                                            setMappingSearchInput(
                                                event.target.value,
                                            )
                                        }
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter') {
                                                event.preventDefault();
                                                applyMappingSearch();
                                            }
                                        }}
                                        placeholder={t(
                                            'page.marketplace_connections.mapping_search_placeholder',
                                        )}
                                        aria-label={t(
                                            'page.marketplace_connections.mapping_search_placeholder',
                                        )}
                                        className="max-w-sm rounded-lg"
                                    />
                                    {canCreate && (
                                        <Button
                                            onClick={() => {
                                                setEditingMapping(null);
                                                setMappingFormOpen(true);
                                            }}
                                        >
                                            {t(
                                                'page.marketplace_connections.mapping_add',
                                            )}
                                        </Button>
                                    )}
                                </div>

                                <div className="hidden rounded-xl bg-card md:block">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.mapping_column_product',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.mapping_column_external_product_id',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.mapping_column_external_sku',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {t(
                                                        'page.marketplace_connections.mapping_column_safety_buffer',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.mapping_column_status',
                                                    )}
                                                </TableHead>
                                                {mappingHasActions && (
                                                    <TableHead className="sticky right-0 bg-card text-right">
                                                        {t(
                                                            'page.marketplace_connections.column_actions',
                                                        )}
                                                    </TableHead>
                                                )}
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {mappingsQuery.isLoading ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={
                                                            mappingHasActions
                                                                ? 6
                                                                : 5
                                                        }
                                                        className="py-8 text-center text-sm text-muted-foreground"
                                                    >
                                                        {t('common.loading')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : mappings.length === 0 ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={
                                                            mappingHasActions
                                                                ? 6
                                                                : 5
                                                        }
                                                        className="py-8 text-center text-sm text-muted-foreground"
                                                    >
                                                        {t(
                                                            'page.marketplace_connections.mapping_empty',
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ) : (
                                                mappings.map((mapping) => (
                                                    <TableRow
                                                        key={mapping.ulid}
                                                    >
                                                        <TableCell>
                                                            <div className="space-y-0.5">
                                                                <p className="font-medium">
                                                                    {mapping
                                                                        .product
                                                                        ?.name ??
                                                                        t(
                                                                            'page.marketplace_connections.not_set',
                                                                        )}
                                                                </p>
                                                                <p className="text-xs text-muted-foreground">
                                                                    {mapping
                                                                        .product
                                                                        ?.code ??
                                                                        '-'}
                                                                </p>
                                                            </div>
                                                        </TableCell>
                                                        <TableCell>
                                                            {
                                                                mapping.external_product_id
                                                            }
                                                        </TableCell>
                                                        <TableCell className="text-muted-foreground">
                                                            {mapping.external_sku ??
                                                                '-'}
                                                        </TableCell>
                                                        <TableCell
                                                            className="text-right tabular-nums"
                                                            data-testid="mapping-safety-buffer"
                                                        >
                                                            {renderMappingBuffer(
                                                                mapping,
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            <Badge
                                                                variant={
                                                                    mapping.is_active
                                                                        ? 'success'
                                                                        : 'secondary'
                                                                }
                                                            >
                                                                {mapping.is_active
                                                                    ? t(
                                                                          'page.marketplace_connections.status_active',
                                                                      )
                                                                    : t(
                                                                          'page.marketplace_connections.status_inactive',
                                                                      )}
                                                            </Badge>
                                                        </TableCell>
                                                        {mappingHasActions && (
                                                            <TableCell className="sticky right-0 bg-card text-right">
                                                                {renderMappingActions(
                                                                    mapping,
                                                                )}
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
                                    data-testid="marketplace-mapping-cards"
                                >
                                    {mappingsQuery.isLoading ? (
                                        <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                            {t('common.loading')}
                                        </div>
                                    ) : mappings.length === 0 ? (
                                        <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                            {t(
                                                'page.marketplace_connections.mapping_empty',
                                            )}
                                        </div>
                                    ) : (
                                        mappings.map((mapping) => (
                                            <article
                                                key={mapping.ulid}
                                                className="min-w-0 rounded-xl bg-card p-4"
                                            >
                                                <div className="flex items-start justify-between gap-2">
                                                    <div className="min-w-0 flex-1 space-y-0.5">
                                                        <p className="truncate font-medium">
                                                            {mapping.product
                                                                ?.name ??
                                                                t(
                                                                    'page.marketplace_connections.not_set',
                                                                )}
                                                        </p>
                                                        <p className="truncate text-xs text-muted-foreground">
                                                            {mapping.product
                                                                ?.code ?? '-'}
                                                        </p>
                                                    </div>
                                                    {mappingHasActions && (
                                                        <div className="shrink-0">
                                                            {renderMappingActions(
                                                                mapping,
                                                            )}
                                                        </div>
                                                    )}
                                                </div>
                                                <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                                    <Badge
                                                        variant={
                                                            mapping.is_active
                                                                ? 'success'
                                                                : 'secondary'
                                                        }
                                                    >
                                                        {mapping.is_active
                                                            ? t(
                                                                  'page.marketplace_connections.status_active',
                                                              )
                                                            : t(
                                                                  'page.marketplace_connections.status_inactive',
                                                              )}
                                                    </Badge>
                                                </div>
                                                <div className="mt-3 space-y-1 text-xs">
                                                    <dl className="flex min-w-0 items-baseline justify-between gap-3">
                                                        <dt className="shrink-0 text-muted-foreground">
                                                            {t(
                                                                'page.marketplace_connections.mapping_column_external_product_id',
                                                            )}
                                                        </dt>
                                                        <dd className="min-w-0 truncate text-right">
                                                            {
                                                                mapping.external_product_id
                                                            }
                                                        </dd>
                                                    </dl>
                                                    <dl className="flex min-w-0 items-baseline justify-between gap-3">
                                                        <dt className="shrink-0 text-muted-foreground">
                                                            {t(
                                                                'page.marketplace_connections.mapping_column_external_sku',
                                                            )}
                                                        </dt>
                                                        <dd className="min-w-0 truncate text-right">
                                                            {mapping.external_sku ??
                                                                '-'}
                                                        </dd>
                                                    </dl>
                                                    <dl className="flex min-w-0 items-baseline justify-between gap-3">
                                                        <dt className="shrink-0 text-muted-foreground">
                                                            {t(
                                                                'page.marketplace_connections.mapping_column_safety_buffer',
                                                            )}
                                                        </dt>
                                                        <dd
                                                            className="min-w-0 truncate text-right tabular-nums"
                                                            data-testid="mapping-safety-buffer-mobile"
                                                        >
                                                            {renderMappingBuffer(
                                                                mapping,
                                                            )}
                                                        </dd>
                                                    </dl>
                                                </div>
                                            </article>
                                        ))
                                    )}
                                </div>

                                <DataTablePagination
                                    pagination={{
                                        page: mappingMeta.current_page,
                                        per_page: mappingMeta.per_page,
                                        total: mappingMeta.total,
                                        last_page: mappingMeta.last_page,
                                        from: mappingMeta.from ?? 0,
                                        to: mappingMeta.to ?? 0,
                                    }}
                                    onPageChange={setMappingPage}
                                    onPageSizeChange={(perPage) => {
                                        setMappingPerPage(perPage);
                                        setMappingPage(1);
                                    }}
                                    disabled={mappingsQuery.isLoading}
                                />
                            </div>
                        </TabsContent>

                        <TabsContent value="sync_logs">
                            <div className="flex flex-col gap-3">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Select
                                        value={logDirection || 'all'}
                                        onValueChange={(value) => {
                                            setLogDirection(
                                                value === 'all' ? '' : value,
                                            );
                                            setLogPage(1);
                                        }}
                                    >
                                        <SelectTrigger
                                            className="w-44"
                                            aria-label={t(
                                                'page.marketplace_connections.logs_filter_direction',
                                            )}
                                        >
                                            <span className="flex-1 truncate text-left">
                                                {logDirection === ''
                                                    ? t(
                                                          'page.marketplace_connections.logs_all_directions',
                                                      )
                                                    : t(
                                                          directionLabelKey(
                                                              logDirection,
                                                          ),
                                                      )}
                                            </span>
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">
                                                {t(
                                                    'page.marketplace_connections.logs_all_directions',
                                                )}
                                            </SelectItem>
                                            {MARKETPLACE_DIRECTIONS.map(
                                                (direction) => (
                                                    <SelectItem
                                                        key={direction}
                                                        value={direction}
                                                    >
                                                        {t(
                                                            directionLabelKey(
                                                                direction,
                                                            ),
                                                        )}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                    <Select
                                        value={logStatus || 'all'}
                                        onValueChange={(value) => {
                                            setLogStatus(
                                                value === 'all' ? '' : value,
                                            );
                                            setLogPage(1);
                                        }}
                                    >
                                        <SelectTrigger
                                            className="w-44"
                                            aria-label={t(
                                                'page.marketplace_connections.logs_filter_status',
                                            )}
                                        >
                                            <span className="flex-1 truncate text-left">
                                                {logStatus === ''
                                                    ? t(
                                                          'page.marketplace_connections.logs_all_statuses',
                                                      )
                                                    : t(
                                                          syncStatusLabelKey(
                                                              logStatus,
                                                          ),
                                                      )}
                                            </span>
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">
                                                {t(
                                                    'page.marketplace_connections.logs_all_statuses',
                                                )}
                                            </SelectItem>
                                            {MARKETPLACE_SYNC_STATUSES.map(
                                                (status) => (
                                                    <SelectItem
                                                        key={status}
                                                        value={status}
                                                    >
                                                        {t(
                                                            syncStatusLabelKey(
                                                                status,
                                                            ),
                                                        )}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                    <Select
                                        value={logEntityType || 'all'}
                                        onValueChange={(value) => {
                                            setLogEntityType(
                                                value === 'all' ? '' : value,
                                            );
                                            setLogPage(1);
                                        }}
                                    >
                                        <SelectTrigger
                                            className="w-48"
                                            aria-label={t(
                                                'page.marketplace_connections.logs_filter_entity_type',
                                            )}
                                        >
                                            <span className="flex-1 truncate text-left">
                                                {logEntityType === ''
                                                    ? t(
                                                          'page.marketplace_connections.logs_all_entity_types',
                                                      )
                                                    : t(
                                                          entityTypeLabelKey(
                                                              logEntityType,
                                                          ),
                                                      )}
                                            </span>
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">
                                                {t(
                                                    'page.marketplace_connections.logs_all_entity_types',
                                                )}
                                            </SelectItem>
                                            {MARKETPLACE_ENTITY_TYPES.map(
                                                (entityType) => (
                                                    <SelectItem
                                                        key={entityType}
                                                        value={entityType}
                                                    >
                                                        {t(
                                                            entityTypeLabelKey(
                                                                entityType,
                                                            ),
                                                        )}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div className="rounded-xl bg-card">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.logs_column_time',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.logs_column_direction',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.logs_column_entity',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.logs_column_status',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'page.marketplace_connections.logs_column_message',
                                                    )}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {logsQuery.isLoading ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={5}
                                                        className="py-8 text-center text-sm text-muted-foreground"
                                                    >
                                                        {t('common.loading')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : logsQuery.isError ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={5}
                                                        className="py-8 text-center text-sm text-muted-foreground"
                                                    >
                                                        {t(
                                                            'page.marketplace_connections.logs_load_failed',
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ) : logs.length === 0 ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={5}
                                                        className="py-8 text-center text-sm text-muted-foreground"
                                                    >
                                                        {t(
                                                            'page.marketplace_connections.logs_empty',
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ) : (
                                                logs.map(
                                                    (
                                                        log: MarketplaceSyncLog,
                                                    ) => (
                                                        <TableRow key={log.id}>
                                                            <TableCell className="whitespace-nowrap text-muted-foreground tabular-nums">
                                                                {formatDateTime(
                                                                    log.created_at,
                                                                )}
                                                            </TableCell>
                                                            <TableCell>
                                                                <Badge variant="outline">
                                                                    {t(
                                                                        directionLabelKey(
                                                                            log.direction,
                                                                        ),
                                                                    )}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell>
                                                                {t(
                                                                    entityTypeLabelKey(
                                                                        log.entity_type,
                                                                    ),
                                                                )}
                                                            </TableCell>
                                                            <TableCell>
                                                                <Badge
                                                                    variant={statusBadgeVariant(
                                                                        log.status,
                                                                    )}
                                                                >
                                                                    {t(
                                                                        syncStatusLabelKey(
                                                                            log.status,
                                                                        ),
                                                                    )}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell className="max-w-md truncate text-muted-foreground">
                                                                {log.message ??
                                                                    '-'}
                                                            </TableCell>
                                                        </TableRow>
                                                    ),
                                                )
                                            )}
                                        </TableBody>
                                    </Table>
                                </div>

                                <DataTablePagination
                                    pagination={{
                                        page: logMeta.current_page,
                                        per_page: logMeta.per_page,
                                        total: logMeta.total,
                                        last_page: logMeta.last_page,
                                        from: logMeta.from ?? 0,
                                        to: logMeta.to ?? 0,
                                    }}
                                    onPageChange={setLogPage}
                                    onPageSizeChange={(perPage) => {
                                        setLogPerPage(perPage);
                                        setLogPage(1);
                                    }}
                                    disabled={logsQuery.isLoading}
                                />
                            </div>
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>

            <MarketplaceConnectionFormDialog
                open={connectionFormOpen}
                onOpenChange={setConnectionFormOpen}
                entity={connection}
                isLoading={saveConnection.isPending}
                isTesting={testConnection.isPending}
                onSubmit={handleConnectionSubmit}
                onTestConnection={(entity) =>
                    testConnection.mutate(entity.ulid)
                }
            />

            <MarketplaceProductMappingFormDialog
                open={mappingFormOpen}
                onOpenChange={(open) => {
                    setMappingFormOpen(open);
                    if (!open) {
                        setEditingMapping(null);
                    }
                }}
                entity={editingMapping}
                isLoading={saveMapping.isPending}
                onSubmit={handleMappingSubmit}
            />

            <DeleteConfirmationDialog<MarketplaceProductMapping>
                open={deletingMapping !== null}
                onOpenChange={(open) => !open && setDeletingMapping(null)}
                item={deletingMapping}
                title={t('page.marketplace_connections.mapping_delete_title')}
                isLoading={deleteMapping.isPending}
                onConfirm={() =>
                    deletingMapping &&
                    deleteMapping.mutate(deletingMapping.ulid)
                }
                getDeleteMessage={(mapping) =>
                    t('page.marketplace_connections.mapping_delete_message', {
                        name:
                            mapping.product?.name ??
                            mapping.external_product_id,
                    })
                }
            />

            <DeleteConfirmationDialog<{ name: string }>
                open={connectionDeleteOpen}
                onOpenChange={setConnectionDeleteOpen}
                item={{ name: connection.name }}
                title={t('page.marketplace_connections.delete_title')}
                isLoading={deleteConnection.isPending}
                onConfirm={() => deleteConnection.mutate(connection.ulid)}
                getDeleteMessage={() =>
                    t('page.marketplace_connections.delete_message', {
                        name: connection.name,
                    })
                }
            />
        </>
    );
}

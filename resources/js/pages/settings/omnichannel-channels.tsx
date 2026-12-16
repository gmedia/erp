'use client';

import { MessagesSquare, MoreHorizontal, Settings2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Helmet } from 'react-helmet-async';

import { DataTablePagination } from '@/components/common/DataTablePagination';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { SettingsSection, SettingsShell } from '@/components/common/settings';
import {
    ChannelFormDialog,
    toChannelPayload,
    type ChannelFormValues,
} from '@/components/omnichannel/ChannelFormDialog';
import {
    omnichannelChannelTypeKey,
    type OmnichannelChannel,
} from '@/components/omnichannel/omnichannel-helpers';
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
    useDeleteOmnichannelChannel,
    useOmnichannelChannels,
    useSaveOmnichannelChannel,
    useTestOmnichannelConnection,
} from '@/hooks/useOmnichannel';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/utils/formatters';

export default function OmnichannelChannelsSettingsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<OmnichannelChannel | null>(null);
    const [deleting, setDeleting] = useState<OmnichannelChannel | null>(null);
    const [searchValue, setSearchValue] = useState('');

    const {
        filters,
        pagination,
        handleFilterChange,
        handlePageChange,
        handlePageSizeChange,
    } = useCrudFilters({
        initialFilters: { search: '' },
    });

    useEffect(() => {
        setSearchValue(filters.search);
    }, [filters.search]);

    const channelsQuery = useOmnichannelChannels({
        page: pagination.page,
        per_page: pagination.per_page,
        q: filters.search || undefined,
    });

    const saveMutation = useSaveOmnichannelChannel(() => {
        setFormOpen(false);
        setEditing(null);
    });
    const deleteMutation = useDeleteOmnichannelChannel(() => setDeleting(null));
    const testConnection = useTestOmnichannelConnection();

    const canCreate = can('omnichannel_inbox.create');
    const canEdit = can('omnichannel_inbox.edit');
    const canDelete = can('omnichannel_inbox.delete');
    const canTest = canEdit;

    const channels = channelsQuery.data?.data ?? [];
    const meta = channelsQuery.data?.meta ?? {
        current_page: pagination.page,
        per_page: pagination.per_page,
        total: 0,
        last_page: 1,
        from: 0,
        to: 0,
    };

    const pageTitle = t('page.omnichannel_channels.title');

    const submitSearch = () => {
        if (searchValue !== filters.search) {
            handleFilterChange({ search: searchValue });
        }
    };

    const openCreate = () => {
        setEditing(null);
        setFormOpen(true);
    };

    const openEdit = (channel: OmnichannelChannel) => {
        setEditing(channel);
        setFormOpen(true);
    };

    const handleSubmit = (values: ChannelFormValues) => {
        saveMutation.mutate({
            ulid: editing?.ulid,
            payload: toChannelPayload(values, !editing),
        });
    };

    const hasRowActions = canEdit || canDelete || canTest;

    const renderActions = (channel: OmnichannelChannel) => (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    aria-label={t('page.omnichannel_channels.actions')}
                >
                    <MoreHorizontal className="size-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuLabel>
                    {t('page.omnichannel_channels.actions')}
                </DropdownMenuLabel>
                {canEdit && (
                    <DropdownMenuItem onClick={() => openEdit(channel)}>
                        {t('page.omnichannel_channels.edit')}
                    </DropdownMenuItem>
                )}
                {canTest && (
                    <DropdownMenuItem
                        onClick={() => testConnection.mutate(channel.ulid)}
                    >
                        {t('page.omnichannel_channels.test_connection')}
                    </DropdownMenuItem>
                )}
                {canDelete && (
                    <DropdownMenuItem
                        className="text-destructive-foreground focus:text-destructive-foreground"
                        onClick={() => setDeleting(channel)}
                    >
                        {t('page.omnichannel_channels.delete')}
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: t('menu.crm'), href: '#' },
                    {
                        title: pageTitle,
                        href: '/settings/omnichannel-channels',
                    },
                ]}
            >
                <SettingsShell
                    title={pageTitle}
                    description={t('page.omnichannel_channels.description')}
                    items={[
                        {
                            title: t('page.omnichannel_inbox.title'),
                            href: '/crm/inbox',
                            icon: MessagesSquare,
                            active: false,
                        },
                        {
                            title: pageTitle,
                            href: '/settings/omnichannel-channels',
                            icon: Settings2,
                            active: true,
                        },
                    ]}
                >
                    <SettingsSection
                        title={t('page.omnichannel_channels.section_title')}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <Input
                                value={searchValue}
                                onChange={(event) =>
                                    setSearchValue(event.target.value)
                                }
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        event.preventDefault();
                                        submitSearch();
                                    }
                                }}
                                placeholder={t(
                                    'page.omnichannel_channels.search_placeholder',
                                )}
                                aria-label={t(
                                    'page.omnichannel_channels.search_placeholder',
                                )}
                                className="max-w-sm rounded-lg"
                            />
                            {canCreate && (
                                <Button onClick={openCreate}>
                                    {t('page.omnichannel_channels.add')}
                                </Button>
                            )}
                        </div>

                        <div className="hidden rounded-xl bg-card md:block">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>
                                            {t(
                                                'page.omnichannel_channels.column_name',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'page.omnichannel_channels.column_type',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'page.omnichannel_channels.column_status',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'page.omnichannel_channels.column_credentials',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'page.omnichannel_channels.column_updated_at',
                                            )}
                                        </TableHead>
                                        {hasRowActions && (
                                            <TableHead className="sticky right-0 bg-card text-right">
                                                {t(
                                                    'page.omnichannel_channels.column_actions',
                                                )}
                                            </TableHead>
                                        )}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {channelsQuery.isLoading ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={hasRowActions ? 6 : 5}
                                                className="py-8 text-center text-sm text-muted-foreground"
                                            >
                                                {t('common.loading')}
                                            </TableCell>
                                        </TableRow>
                                    ) : channels.length === 0 ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={hasRowActions ? 6 : 5}
                                                className="py-8 text-center text-sm text-muted-foreground"
                                            >
                                                {t(
                                                    'page.omnichannel_channels.empty',
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        channels.map((channel) => (
                                            <TableRow key={channel.ulid}>
                                                <TableCell>
                                                    <div className="space-y-0.5">
                                                        <p className="font-medium">
                                                            {channel.name}
                                                        </p>
                                                        <p className="text-xs text-muted-foreground">
                                                            {channel.branch
                                                                ?.name ??
                                                                t(
                                                                    'page.omnichannel_channels.not_set',
                                                                )}
                                                        </p>
                                                    </div>
                                                </TableCell>
                                                <TableCell>
                                                    <Badge variant="outline">
                                                        {t(
                                                            omnichannelChannelTypeKey(
                                                                channel.channel_type,
                                                            ),
                                                        )}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell>
                                                    <Badge
                                                        variant={
                                                            channel.is_active
                                                                ? 'success'
                                                                : 'secondary'
                                                        }
                                                    >
                                                        {channel.is_active
                                                            ? t(
                                                                  'page.omnichannel_channels.status_active',
                                                              )
                                                            : t(
                                                                  'page.omnichannel_channels.status_inactive',
                                                              )}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell>
                                                    <Badge
                                                        variant={
                                                            channel.has_credentials
                                                                ? 'success'
                                                                : 'outline'
                                                        }
                                                    >
                                                        {channel.has_credentials
                                                            ? t(
                                                                  'page.omnichannel_channels.credentials_configured',
                                                              )
                                                            : t(
                                                                  'page.omnichannel_channels.credentials_missing',
                                                              )}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="text-muted-foreground tabular-nums">
                                                    {channel.updated_at
                                                        ? formatDateTime(
                                                              channel.updated_at,
                                                          )
                                                        : '-'}
                                                </TableCell>
                                                {hasRowActions && (
                                                    <TableCell className="sticky right-0 bg-card text-right">
                                                        {renderActions(channel)}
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
                            data-testid="omnichannel-channel-cards"
                        >
                            {channelsQuery.isLoading ? (
                                <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                    {t('common.loading')}
                                </div>
                            ) : channels.length === 0 ? (
                                <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                    {t('page.omnichannel_channels.empty')}
                                </div>
                            ) : (
                                channels.map((channel) => (
                                    <article
                                        key={channel.ulid}
                                        className="min-w-0 rounded-xl bg-card p-4"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0 flex-1 space-y-0.5">
                                                <p className="truncate font-medium">
                                                    {channel.name}
                                                </p>
                                                <p className="truncate text-xs text-muted-foreground">
                                                    {channel.branch?.name ??
                                                        t(
                                                            'page.omnichannel_channels.not_set',
                                                        )}
                                                </p>
                                            </div>
                                            {hasRowActions && (
                                                <div className="shrink-0">
                                                    {renderActions(channel)}
                                                </div>
                                            )}
                                        </div>
                                        <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                            <Badge variant="outline">
                                                {t(
                                                    omnichannelChannelTypeKey(
                                                        channel.channel_type,
                                                    ),
                                                )}
                                            </Badge>
                                            <Badge
                                                variant={
                                                    channel.is_active
                                                        ? 'success'
                                                        : 'secondary'
                                                }
                                            >
                                                {channel.is_active
                                                    ? t(
                                                          'page.omnichannel_channels.status_active',
                                                      )
                                                    : t(
                                                          'page.omnichannel_channels.status_inactive',
                                                      )}
                                            </Badge>
                                            <Badge
                                                variant={
                                                    channel.has_credentials
                                                        ? 'success'
                                                        : 'outline'
                                                }
                                            >
                                                {channel.has_credentials
                                                    ? t(
                                                          'page.omnichannel_channels.credentials_configured',
                                                      )
                                                    : t(
                                                          'page.omnichannel_channels.credentials_missing',
                                                      )}
                                            </Badge>
                                        </div>
                                        <dl className="mt-3 flex items-baseline justify-between gap-3 text-xs">
                                            <dt className="shrink-0 text-muted-foreground">
                                                {t(
                                                    'page.omnichannel_channels.column_updated_at',
                                                )}
                                            </dt>
                                            <dd className="min-w-0 truncate text-right text-muted-foreground tabular-nums">
                                                {channel.updated_at
                                                    ? formatDateTime(
                                                          channel.updated_at,
                                                      )
                                                    : '-'}
                                            </dd>
                                        </dl>
                                    </article>
                                ))
                            )}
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
                            disabled={channelsQuery.isLoading}
                        />
                    </SettingsSection>
                </SettingsShell>
            </AppLayout>

            <ChannelFormDialog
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
                onTestConnection={(channel) =>
                    testConnection.mutate(channel.ulid)
                }
            />

            <DeleteConfirmationDialog<OmnichannelChannel>
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                item={deleting}
                title={t('page.omnichannel_channels.delete_title')}
                isLoading={deleteMutation.isPending}
                onConfirm={() =>
                    deleting && deleteMutation.mutate(deleting.ulid)
                }
                getDeleteMessage={(channel) =>
                    t('page.omnichannel_channels.delete_message', {
                        name: channel.name,
                    })
                }
            />
        </>
    );
}

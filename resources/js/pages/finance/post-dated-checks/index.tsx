'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { useListTable } from '@/components/common/list-table';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import {
    POST_DATED_CHECK_ENDPOINT,
    POST_DATED_CHECK_QUERY_KEY,
    type PostDatedCheck,
} from './post-dated-checks-helpers';
import {
    PostDatedCheckBounceDialog,
    PostDatedCheckClearDialog,
    PostDatedCheckDepositDialog,
} from './PostDatedCheckActionDialogs';
import { createPostDatedCheckColumns } from './PostDatedCheckColumns';
import { PostDatedCheckDetailDialog } from './PostDatedCheckDetailDialog';
import { PostDatedCheckFormDialog } from './PostDatedCheckFormDialog';
import { PostDatedCheckSummaryCards } from './PostDatedCheckSummaryCards';
import { PostDatedCheckToolbar } from './PostDatedCheckToolbar';
import { usePostDatedCheckMutations } from './usePostDatedCheckMutations';

interface ListResponse {
    data: PostDatedCheck[];
    meta?: {
        current_page?: number;
        per_page?: number;
        total?: number;
        last_page?: number;
        from?: number;
        to?: number;
    };
}

export default function PostDatedChecksPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(15);
    const [directionFilter, setDirectionFilter] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [maturityDate, setMaturityDate] = useState('');
    const [createOpen, setCreateOpen] = useState(false);
    const [depositItem, setDepositItem] = useState<PostDatedCheck | null>(null);
    const [clearItem, setClearItem] = useState<PostDatedCheck | null>(null);
    const [bounceItem, setBounceItem] = useState<PostDatedCheck | null>(null);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);

    const canCreate = can('post_dated_check.create');
    const canEdit = can('post_dated_check.edit');

    const query = useQuery<ListResponse>({
        queryKey: [
            ...POST_DATED_CHECK_QUERY_KEY,
            'list',
            table.page,
            table.perPage,
            table.search,
            directionFilter,
            statusFilter,
            maturityDate,
        ],
        queryFn: async () => {
            const response = await axios.get<ListResponse>(
                POST_DATED_CHECK_ENDPOINT,
                {
                    params: {
                        page: table.page,
                        per_page: table.perPage,
                        search: table.search === '' ? undefined : table.search,
                        direction:
                            directionFilter === ''
                                ? undefined
                                : directionFilter,
                        status: statusFilter === '' ? undefined : statusFilter,
                        maturity_date:
                            maturityDate === '' ? undefined : maturityDate,
                    },
                },
            );

            return response.data;
        },
    });

    const mutations = usePostDatedCheckMutations();
    const columns = useMemo(() => createPostDatedCheckColumns(), []);

    const meta = query.data?.meta;
    const pagination = {
        page: meta?.current_page ?? table.page,
        per_page: meta?.per_page ?? table.perPage,
        total: meta?.total ?? 0,
        last_page: meta?.last_page ?? 1,
        from: meta?.from ?? 0,
        to: meta?.to ?? 0,
    };

    const handleReset = () => {
        table.resetSearch();
        setDirectionFilter('');
        setStatusFilter('');
        setMaturityDate('');
    };

    const renderRowActions = (item: PostDatedCheck) => {
        const items = [
            <DropdownMenuItem
                key="view"
                onClick={() => setDetailUlid(item.ulid)}
            >
                {t('page.post_dated_checks.action.view')}
            </DropdownMenuItem>,
        ];

        const actionable =
            item.status === 'received' || item.status === 'deposited';

        if (
            canEdit &&
            item.direction === 'receivable' &&
            item.status === 'received'
        ) {
            items.push(
                <DropdownMenuItem
                    key="deposit"
                    onClick={() => setDepositItem(item)}
                >
                    {t('page.post_dated_checks.action.deposit')}
                </DropdownMenuItem>,
            );
        }

        if (canEdit && actionable) {
            items.push(
                <DropdownMenuItem
                    key="clear"
                    onClick={() => setClearItem(item)}
                >
                    {t('page.post_dated_checks.action.clear')}
                </DropdownMenuItem>,
                <DropdownMenuItem
                    key="bounce"
                    className="text-destructive-foreground focus:text-destructive-foreground"
                    onClick={() => setBounceItem(item)}
                >
                    {t('page.post_dated_checks.action.bounce')}
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    return (
        <>
            <Helmet>
                <title>{t('page.post_dated_checks.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.accounting'), href: '#' },
                    {
                        title: t('page.post_dated_checks.title'),
                        href: '/finance/post-dated-checks',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('page.post_dated_checks.title')}
                        description={t('page.post_dated_checks.description')}
                    />

                    <PostDatedCheckSummaryCards />

                    <PostDatedCheckToolbar
                        search={table.search}
                        onSearchChange={table.onSearchChange}
                        direction={directionFilter}
                        onDirectionChange={(value) => {
                            setDirectionFilter(value);
                            table.setPage(1);
                        }}
                        status={statusFilter}
                        onStatusChange={(value) => {
                            setStatusFilter(value);
                            table.setPage(1);
                        }}
                        maturityDate={maturityDate}
                        onMaturityDateChange={(value) => {
                            setMaturityDate(value);
                            table.setPage(1);
                        }}
                        onReset={handleReset}
                        onCreate={() => setCreateOpen(true)}
                        canCreate={canCreate}
                    />

                    {query.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('page.post_dated_checks.load_error')}
                            action={
                                <Button
                                    type="button"
                                    variant="link"
                                    size="sm"
                                    className="h-auto p-0 text-current"
                                    onClick={() => void query.refetch()}
                                >
                                    {t('common.refresh')}
                                </Button>
                            }
                        />
                    ) : null}

                    <DataTable<PostDatedCheck>
                        columns={columns}
                        data={query.data?.data ?? []}
                        pagination={pagination}
                        onPageChange={table.setPage}
                        onPageSizeChange={table.onPageSizeChange}
                        onSearchChange={table.onSearchChange}
                        isLoading={query.isLoading}
                        filterValue={table.search}
                        filters={{}}
                        onFilterChange={() => undefined}
                        onResetFilters={handleReset}
                        exportEndpoint=""
                        hideToolbar
                        entityName={t('page.post_dated_checks.title')}
                        emptyState={t('page.post_dated_checks.empty')}
                        getExtraActionItems={renderRowActions}
                    />
                </div>
            </AppLayout>

            {createOpen ? (
                <PostDatedCheckFormDialog
                    isSaving={mutations.createMutation.isPending}
                    onClose={() => setCreateOpen(false)}
                    onSubmit={(payload) =>
                        mutations.createMutation.mutate(payload, {
                            onSuccess: () => setCreateOpen(false),
                        })
                    }
                />
            ) : null}

            {depositItem ? (
                <PostDatedCheckDepositDialog
                    check={depositItem}
                    isSaving={mutations.actionMutation.isPending}
                    onClose={() => setDepositItem(null)}
                    onSubmit={(payload) =>
                        mutations.actionMutation.mutate(
                            {
                                ulid: depositItem.ulid,
                                action: 'deposit',
                                payload,
                            },
                            { onSuccess: () => setDepositItem(null) },
                        )
                    }
                />
            ) : null}

            {clearItem ? (
                <PostDatedCheckClearDialog
                    check={clearItem}
                    isSaving={mutations.actionMutation.isPending}
                    onClose={() => setClearItem(null)}
                    onSubmit={(payload) =>
                        mutations.actionMutation.mutate(
                            {
                                ulid: clearItem.ulid,
                                action: 'clear',
                                payload,
                            },
                            { onSuccess: () => setClearItem(null) },
                        )
                    }
                />
            ) : null}

            {bounceItem ? (
                <PostDatedCheckBounceDialog
                    isSaving={mutations.actionMutation.isPending}
                    onClose={() => setBounceItem(null)}
                    onSubmit={(payload) =>
                        mutations.actionMutation.mutate(
                            {
                                ulid: bounceItem.ulid,
                                action: 'bounce',
                                payload,
                            },
                            { onSuccess: () => setBounceItem(null) },
                        )
                    }
                />
            ) : null}

            <PostDatedCheckDetailDialog
                ulid={detailUlid}
                onClose={() => setDetailUlid(null)}
            />
        </>
    );
}

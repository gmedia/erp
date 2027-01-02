'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createAsyncSelectFilterField,
    createDateFilterFields,
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import {
    BLANKET_AGREEMENT_ENDPOINT,
    BLANKET_AGREEMENT_QUERY_KEY,
    BLANKET_AGREEMENT_STATUSES,
    ui,
    type BlanketAgreement,
    type PaginatedResponse,
} from './blanket-agreements-types';
import { blanketAgreementColumns } from './BlanketAgreementColumns';
import { CreateBlanketAgreementDialog } from './CreateBlanketAgreementDialog';

const PER_PAGE = 15;

const FILTER_FIELDS: FieldDescriptor[] = [
    createSelectFilterField(
        'status',
        { key: 'blanket_agreements.ui.filter.status', fallback: 'Status' },
        translatedOptions(
            'blanket_agreements.ui.status.',
            BLANKET_AGREEMENT_STATUSES.map(
                (status) => [status, status] as const,
            ),
        ),
        {
            key: 'blanket_agreements.ui.filter.all_statuses',
            fallback: 'All statuses',
        },
    ),
    createAsyncSelectFilterField(
        'supplier_id',
        { key: 'blanket_agreements.ui.filter.supplier', fallback: 'Supplier' },
        '/api/suppliers',
        {
            key: 'blanket_agreements.ui.filter.all_suppliers',
            fallback: 'All suppliers',
        },
    ),
    ...createDateFilterFields([
        {
            name: 'active_on',
            label: {
                key: 'blanket_agreements.ui.filter.active_on',
                fallback: 'Active on',
            },
            placeholder: {
                key: 'blanket_agreements.ui.filter.active_on',
                fallback: 'Active on',
            },
        },
    ]),
];

export default function BlanketAgreementsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const canView = can('blanket_agreement');
    const canCreate = can('blanket_agreement.create');
    const canDelete = can('blanket_agreement.delete');

    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(PER_PAGE);
    const [search, setSearch] = useState('');
    const [filters, setFilters] = useState<Record<string, string>>({});
    const [createOpen, setCreateOpen] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState<BlanketAgreement | null>(
        null,
    );

    const listQuery = useQuery({
        queryKey: [
            ...BLANKET_AGREEMENT_QUERY_KEY,
            'list',
            page,
            perPage,
            search,
            filters,
        ],
        enabled: canView,
        queryFn: async () => {
            const response = await axios.get<
                PaginatedResponse<BlanketAgreement>
            >(BLANKET_AGREEMENT_ENDPOINT, {
                params: {
                    page,
                    per_page: perPage,
                    search: search.trim() === '' ? undefined : search.trim(),
                    status: filters.status || undefined,
                    supplier_id: filters.supplier_id || undefined,
                    active_on: filters.active_on || undefined,
                },
            });

            return response.data;
        },
    });

    const createMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) =>
            axios.post(BLANKET_AGREEMENT_ENDPOINT, payload),
        onSuccess: async (response) => {
            const created = response.data?.data as BlanketAgreement | undefined;
            toast.success(
                ui(t, 'toast.created', { number: created?.number ?? '' }),
            );
            setCreateOpen(false);
            setPage(1);
            await queryClient.invalidateQueries({
                queryKey: BLANKET_AGREEMENT_QUERY_KEY,
            });
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.create_failed')),
    });

    const deleteMutation = useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`${BLANKET_AGREEMENT_ENDPOINT}/${ulid}`);
        },
        onSuccess: async () => {
            toast.success(ui(t, 'toast.deleted'));
            setDeleteTarget(null);
            await queryClient.invalidateQueries({
                queryKey: [...BLANKET_AGREEMENT_QUERY_KEY, 'list'],
            });
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.delete_failed')),
    });

    const rows = listQuery.data?.data ?? [];
    const meta = listQuery.data?.meta;
    const currentPage = meta?.current_page ?? page;
    const pageSize = meta?.per_page ?? perPage;
    const total = meta?.total ?? 0;
    const pagination = {
        page: currentPage,
        per_page: pageSize,
        total,
        last_page: meta?.last_page ?? 1,
        from:
            meta?.from ?? (total === 0 ? 0 : (currentPage - 1) * pageSize + 1),
        to: meta?.to ?? Math.min(total, currentPage * pageSize),
    };

    const handleFilterChange = (
        next: Record<string, string | number | undefined>,
    ) => {
        setFilters(
            Object.fromEntries(
                Object.entries(next)
                    .filter(([, value]) => value !== undefined && value !== '')
                    .map(([key, value]) => [key, String(value)]),
            ),
        );
        setPage(1);
    };

    const handleReset = () => {
        setFilters({});
        setSearch('');
        setPage(1);
    };

    const extraActions = (agreement: BlanketAgreement) => {
        const items = [
            <DropdownMenuItem
                key="view"
                onClick={() =>
                    navigate(`/blanket-agreements/${agreement.ulid}`)
                }
            >
                {ui(t, 'action.view')}
            </DropdownMenuItem>,
        ];

        if (canDelete && agreement.status === 'draft') {
            items.push(
                <DropdownMenuItem
                    key="delete"
                    variant="destructive"
                    onClick={() => setDeleteTarget(agreement)}
                >
                    {ui(t, 'action.delete')}
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    return (
        <>
            <Helmet>
                <title>{ui(t, 'title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    {
                        title: t('menu.blanket_agreements'),
                        href: '/blanket-agreements',
                    },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={ui(t, 'title')}
                        description={ui(t, 'description')}
                        actions={
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    variant="secondary"
                                    onClick={() => void listQuery.refetch()}
                                    disabled={!canView || listQuery.isFetching}
                                >
                                    <RefreshCw className="size-3.5" />
                                    {ui(t, 'refresh')}
                                </Button>
                                {canCreate ? (
                                    <Button
                                        onClick={() => setCreateOpen(true)}
                                        data-testid="blanket-agreement-add"
                                    >
                                        <Plus className="size-3.5" />
                                        {ui(t, 'new')}
                                    </Button>
                                ) : null}
                            </div>
                        }
                    />

                    {!canView ? (
                        <PageBanner
                            tone="warning"
                            title={ui(t, 'no_permission')}
                        />
                    ) : (
                        <div className="rounded-xl bg-card p-2">
                            <DataTable<BlanketAgreement>
                                columns={blanketAgreementColumns}
                                data={rows}
                                pagination={pagination}
                                onPageChange={setPage}
                                onPageSizeChange={(size) => {
                                    setPerPage(size);
                                    setPage(1);
                                }}
                                onSearchChange={(value) => {
                                    setSearch(value);
                                    setPage(1);
                                }}
                                filterValue={search}
                                filters={filters}
                                onFilterChange={handleFilterChange}
                                onResetFilters={handleReset}
                                filterFields={FILTER_FIELDS}
                                searchPlaceholder={ui(t, 'search_placeholder')}
                                isLoading={listQuery.isLoading}
                                emptyState={ui(
                                    t,
                                    listQuery.isError ? 'load_error' : 'empty',
                                )}
                                getExtraActionItems={extraActions}
                                stickySurface="card"
                            />
                        </div>
                    )}
                </div>
            </AppLayout>

            {createOpen ? (
                <CreateBlanketAgreementDialog
                    isSaving={createMutation.isPending}
                    onClose={() => setCreateOpen(false)}
                    onSubmit={async (payload) => {
                        await createMutation.mutateAsync(payload);
                    }}
                />
            ) : null}

            <DeleteConfirmationDialog<BlanketAgreement>
                open={deleteTarget !== null}
                onOpenChange={(open) => !open && setDeleteTarget(null)}
                item={deleteTarget}
                onConfirm={() => {
                    if (deleteTarget) {
                        deleteMutation.mutate(deleteTarget.ulid);
                    }
                }}
                isLoading={deleteMutation.isPending}
                title={ui(t, 'delete.title')}
                getDeleteMessage={(agreement) =>
                    ui(t, 'delete.description', { number: agreement.number })
                }
            />
        </>
    );
}

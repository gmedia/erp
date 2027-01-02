'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { recurringDocumentColumns } from '@/components/recurring-documents/RecurringDocumentColumns';
import { RecurringDocumentFormDialog } from '@/components/recurring-documents/RecurringDocumentFormDialog';
import { RecurringDocumentViewDialog } from '@/components/recurring-documents/RecurringDocumentViewDialog';
import {
    RECURRING_DOCUMENT_ENDPOINT,
    RECURRING_DOCUMENT_FREQUENCIES,
    RECURRING_DOCUMENT_QUERY_KEY,
    RECURRING_DOCUMENT_STATUSES,
    RECURRING_DOCUMENT_TYPES,
    ui,
    type PaginatedResponse,
    type RecurringDocument,
} from '@/components/recurring-documents/types';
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
import { toast } from 'sonner';

const PER_PAGE = 15;

const FILTER_FIELDS: FieldDescriptor[] = [
    createSelectFilterField(
        'status',
        { key: 'recurring_documents.ui.filter.status', fallback: 'Status' },
        translatedOptions(
            'recurring_documents.ui.status.',
            RECURRING_DOCUMENT_STATUSES.map(
                (status) => [status, status] as const,
            ),
        ),
        {
            key: 'recurring_documents.ui.filter.all_statuses',
            fallback: 'All statuses',
        },
    ),
    createSelectFilterField(
        'document_type',
        {
            key: 'recurring_documents.ui.filter.document_type',
            fallback: 'Document Type',
        },
        translatedOptions(
            'recurring_documents.ui.document_type.',
            RECURRING_DOCUMENT_TYPES.map((type) => [type, type] as const),
        ),
        {
            key: 'recurring_documents.ui.filter.all_document_types',
            fallback: 'All document types',
        },
    ),
    createSelectFilterField(
        'frequency',
        {
            key: 'recurring_documents.ui.filter.frequency',
            fallback: 'Frequency',
        },
        translatedOptions(
            'recurring_documents.ui.frequency.',
            RECURRING_DOCUMENT_FREQUENCIES.map(
                (frequency) => [frequency, frequency] as const,
            ),
        ),
        {
            key: 'recurring_documents.ui.filter.all_frequencies',
            fallback: 'All frequencies',
        },
    ),
];

export default function RecurringDocumentsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const canView = can('recurring_document');
    const canCreate = can('recurring_document.create');
    const canEdit = can('recurring_document.edit');
    const canDelete = can('recurring_document.delete');
    const canRun = can('recurring_document.run');

    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(PER_PAGE);
    const [search, setSearch] = useState('');
    const [filters, setFilters] = useState<Record<string, string>>({});
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<RecurringDocument | null>(null);
    const [viewingUlid, setViewingUlid] = useState<string | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<RecurringDocument | null>(
        null,
    );

    const listQuery = useQuery({
        queryKey: [
            ...RECURRING_DOCUMENT_QUERY_KEY,
            'list',
            page,
            perPage,
            search,
            filters,
        ],
        enabled: canView,
        queryFn: async () => {
            const response = await axios.get<
                PaginatedResponse<RecurringDocument>
            >(RECURRING_DOCUMENT_ENDPOINT, {
                params: {
                    page,
                    per_page: perPage,
                    search: search.trim() === '' ? undefined : search.trim(),
                    status: filters.status || undefined,
                    document_type: filters.document_type || undefined,
                    frequency: filters.frequency || undefined,
                },
            });

            return response.data;
        },
    });

    const invalidateDocument = async (ulid: string) => {
        await Promise.all([
            queryClient.invalidateQueries({
                queryKey: [...RECURRING_DOCUMENT_QUERY_KEY, 'list'],
            }),
            queryClient.invalidateQueries({
                queryKey: [...RECURRING_DOCUMENT_QUERY_KEY, 'detail', ulid],
            }),
            queryClient.invalidateQueries({
                queryKey: [...RECURRING_DOCUMENT_QUERY_KEY, 'runs', ulid],
            }),
        ]);
    };

    const createMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) =>
            axios.post<{ data: RecurringDocument }>(
                RECURRING_DOCUMENT_ENDPOINT,
                payload,
            ),
        onSuccess: async (response) => {
            const created = response.data?.data;
            toast.success(
                ui(t, 'toast.created', { code: created?.code ?? '' }),
            );
            setFormOpen(false);
            setEditing(null);
            setPage(1);
            await queryClient.invalidateQueries({
                queryKey: [...RECURRING_DOCUMENT_QUERY_KEY, 'list'],
            });
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.create_failed')),
    });

    const updateMutation = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: Record<string, unknown>;
        }) =>
            axios.put<{ data: RecurringDocument }>(
                `${RECURRING_DOCUMENT_ENDPOINT}/${ulid}`,
                payload,
            ),
        onSuccess: async (response, variables) => {
            const updated = response.data?.data;
            toast.success(
                ui(t, 'toast.updated', { code: updated?.code ?? '' }),
            );
            setFormOpen(false);
            setEditing(null);
            await invalidateDocument(variables.ulid);
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.update_failed')),
    });

    const deleteMutation = useMutation({
        mutationFn: async (document: RecurringDocument) => {
            await axios.delete(
                `${RECURRING_DOCUMENT_ENDPOINT}/${document.ulid}`,
            );
        },
        onSuccess: async (_response, document) => {
            toast.success(ui(t, 'toast.deleted'));
            setDeleteTarget(null);
            await queryClient.invalidateQueries({
                queryKey: [...RECURRING_DOCUMENT_QUERY_KEY, 'list'],
            });
            queryClient.removeQueries({
                queryKey: [
                    ...RECURRING_DOCUMENT_QUERY_KEY,
                    'detail',
                    document.ulid,
                ],
            });
            queryClient.removeQueries({
                queryKey: [
                    ...RECURRING_DOCUMENT_QUERY_KEY,
                    'runs',
                    document.ulid,
                ],
            });
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.delete_failed')),
    });

    const pauseMutation = useMutation({
        mutationFn: async (document: RecurringDocument) => {
            await axios.post(
                `${RECURRING_DOCUMENT_ENDPOINT}/${document.ulid}/pause`,
            );
        },
        onSuccess: async (_response, document) => {
            toast.success(ui(t, 'toast.paused'));
            await invalidateDocument(document.ulid);
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.pause_failed')),
    });

    const resumeMutation = useMutation({
        mutationFn: async (document: RecurringDocument) => {
            await axios.post(
                `${RECURRING_DOCUMENT_ENDPOINT}/${document.ulid}/resume`,
            );
        },
        onSuccess: async (_response, document) => {
            toast.success(ui(t, 'toast.resumed'));
            await invalidateDocument(document.ulid);
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.resume_failed')),
    });

    const runNowMutation = useMutation({
        mutationFn: async (document: RecurringDocument) => {
            await axios.post(
                `${RECURRING_DOCUMENT_ENDPOINT}/${document.ulid}/run-now`,
            );
        },
        onSuccess: async (_response, document) => {
            toast.success(ui(t, 'toast.run_success'));
            await invalidateDocument(document.ulid);
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.run_failed')),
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

    const extraActions = (document: RecurringDocument) => {
        const items = [
            <DropdownMenuItem
                key="view"
                onClick={() => setViewingUlid(document.ulid)}
            >
                {ui(t, 'action.view')}
            </DropdownMenuItem>,
        ];

        if (canEdit && ['active', 'paused'].includes(document.status)) {
            items.push(
                <DropdownMenuItem
                    key="edit"
                    onClick={() => {
                        setEditing(document);
                        setFormOpen(true);
                    }}
                >
                    {ui(t, 'action.edit')}
                </DropdownMenuItem>,
            );
        }

        if (canRun && document.status === 'active') {
            items.push(
                <DropdownMenuItem
                    key="run"
                    onClick={() => runNowMutation.mutate(document)}
                >
                    {ui(t, 'action.run_now')}
                </DropdownMenuItem>,
            );
        }

        if (canEdit && document.status === 'active') {
            items.push(
                <DropdownMenuItem
                    key="pause"
                    onClick={() => pauseMutation.mutate(document)}
                >
                    {ui(t, 'action.pause')}
                </DropdownMenuItem>,
            );
        }

        if (canEdit && document.status === 'paused') {
            items.push(
                <DropdownMenuItem
                    key="resume"
                    onClick={() => resumeMutation.mutate(document)}
                >
                    {ui(t, 'action.resume')}
                </DropdownMenuItem>,
            );
        }

        if (canDelete) {
            items.push(
                <DropdownMenuItem
                    key="delete"
                    variant="destructive"
                    onClick={() => setDeleteTarget(document)}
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
                        title: t('menu.recurring_documents'),
                        href: '/recurring-documents',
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
                                        onClick={() => {
                                            setEditing(null);
                                            setFormOpen(true);
                                        }}
                                        data-testid="recurring-document-add"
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
                            <DataTable<RecurringDocument>
                                columns={recurringDocumentColumns}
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

            {formOpen ? (
                <RecurringDocumentFormDialog
                    key={editing?.ulid ?? 'new'}
                    entity={editing}
                    isSaving={
                        createMutation.isPending || updateMutation.isPending
                    }
                    onClose={() => {
                        setFormOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={async (payload) => {
                        if (editing) {
                            await updateMutation.mutateAsync({
                                ulid: editing.ulid,
                                payload,
                            });
                        } else {
                            await createMutation.mutateAsync(payload);
                        }
                    }}
                />
            ) : null}

            <RecurringDocumentViewDialog
                ulid={viewingUlid}
                onClose={() => setViewingUlid(null)}
            />

            <DeleteConfirmationDialog<RecurringDocument>
                open={deleteTarget !== null}
                onOpenChange={(open) => !open && setDeleteTarget(null)}
                item={deleteTarget}
                onConfirm={() => {
                    if (deleteTarget) {
                        deleteMutation.mutate(deleteTarget);
                    }
                }}
                isLoading={deleteMutation.isPending}
                title={ui(t, 'delete.title')}
                getDeleteMessage={(document) =>
                    ui(t, 'delete.message', { code: document.code })
                }
            />
        </>
    );
}

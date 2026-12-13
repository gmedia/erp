'use client';

import { useOptionalTranslation } from '@/contexts/i18n-context';
import { useCrudFilters, type FilterState } from '@/hooks/useCrudFilters';
import { useCrudMutations } from '@/hooks/useCrudMutations';
import { useCrudQuery } from '@/hooks/useCrudQuery';
import {
    OfflineOperationBlockedError,
    useOfflineOperation,
} from '@/hooks/useOfflineOperation';
import {
    useConsumeAssistantDraftPrefill,
    type AssistantDraftType,
    type DraftActionItem,
} from '@/lib/assistant-draft-prefill';
import axios from '@/lib/axios';
import { type OfflineOperationKey } from '@/lib/offline/operations';
import { handleApiError, type ApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';

function readUpdatedAt(item: object): string | null {
    const value = (item as { updated_at?: unknown }).updated_at;

    return typeof value === 'string' && value !== '' ? value : null;
}

export interface CrudPageConfig<
    T extends object,
    FilterType extends FilterState = FilterState,
> {
    // Basic configuration
    entityName: string;
    toastEntityName?: string;
    apiEndpoint: string;
    queryKey: string[];
    identifierKey?: string;

    // Optional callbacks for customization
    onCreateSuccess?: () => void;
    onUpdateSuccess?: () => void;
    onDeleteSuccess?: () => void;
    onError?: (error: ApiError) => void;
    /** Dipanggil setelah create/update/delete sukses (mis. invalidasi query turunan). */
    onMutationSuccess?: () => void;
    /**
     * Opt-in: petakan submit edit ke operasi offline (stocktake/GR). Mengembalikan `null` untuk
     * jalur CRUD biasa, sehingga modul lain tidak berubah.
     */
    resolveOfflineOperation?: (
        data: unknown,
        selectedItem: T,
    ) => OfflineOperationKey | null;

    loadDetailOnEdit?: boolean;
    detailLoadErrorMessage?: string;

    // Filter configuration
    initialFilters?: FilterType;
    initialPagination?: {
        page: number;
        per_page: number;
    };

    // Custom formatting for delete message
    getDeleteMessage?: (item: T) => string;

    // Draf Asisten AI: bila ada, dialog Tambah dibuka dengan nilai ter-prefill
    draftPrefillType?: AssistantDraftType;
}

export interface CrudPageState<T, FormData, FilterType extends FilterState> {
    // FormData is used in the function signature but not in the interface
    // State
    isFormOpen: boolean;
    selectedItem: T | null;
    draftPrefill: DraftActionItem | null;
    itemToDelete: T | null;
    isViewModalOpen: boolean;
    viewItem: T | null;

    // Data and loading states
    data: T[];
    isLoading: boolean;
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from?: number;
        to?: number;
    };

    // Filters and pagination
    filters: FilterType;
    pagination: { page: number; per_page: number };
    filterValue: string;

    // Mutation states
    isCreating: boolean;
    isUpdating: boolean;
    isDeleting: boolean;

    // Computed values
    tablePagination: {
        page: number;
        per_page: number;
        total: number;
        last_page: number;
        from: number;
        to: number;
    };
    getDeleteMessage: (item: T) => string;

    // Actions
    handleAdd: () => void;
    handleEdit: (item: T) => void;
    handleDelete: (item: T) => void;
    handleFormSubmit: (data: FormData) => void;
    handleDeleteConfirm: () => void;
    handleDeleteCancel: () => void;
    handleFormClose: (open: boolean) => void;
    handleFilterChange: (filters: Partial<FilterType>) => void;
    handleSearchChange: (search: string) => void;
    handlePageChange: (page: number) => void;
    handlePageSizeChange: (per_page: number) => void;
    resetFilters: () => void;
    handleView: (item: T) => void;
    handleViewClose: () => void;
}

export function useCrudPage<
    T extends object,
    FormData,
    FilterType extends FilterState = FilterState,
>(
    config: CrudPageConfig<T, FilterType>,
): CrudPageState<T, FormData, FilterType> {
    // State management
    const [isFormOpen, setIsFormOpen] = useState(false);
    const [selectedItem, setSelectedItem] = useState<T | null>(null);
    const [itemToDelete, setItemToDelete] = useState<T | null>(null);
    const [isViewModalOpen, setIsViewModalOpen] = useState(false);
    const [viewItem, setViewItem] = useState<T | null>(null);
    const consumedDraftPrefill = useConsumeAssistantDraftPrefill(
        config.draftPrefillType ?? null,
    );
    const [activeDraftPrefill, setActiveDraftPrefill] =
        useState<DraftActionItem | null>(null);

    // Filter and pagination management
    const {
        filters,
        pagination,
        setPagination,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
        resetFilters,
    } = useCrudFilters<FilterType>({
        initialFilters:
            config.initialFilters ?? ({ search: '' } as unknown as FilterType),
        initialPagination: config.initialPagination ?? {
            page: 1,
            per_page: 15,
        },
    });

    // CRUD operations
    const { createMutation, updateMutation, deleteMutation } = useCrudMutations<
        T,
        FormData
    >({
        endpoint: config.apiEndpoint,
        queryKey: config.queryKey,
        entityName: config.entityName,
        toastEntityName: config.toastEntityName,
        identifierKey: config.identifierKey,
        onSuccess: () => {
            // Reset pagination to first page after create/update/delete
            setPagination({ page: 1, per_page: pagination.per_page });
            config.onMutationSuccess?.();
        },
        onError: config.onError,
    });

    // Data fetching
    const { data, isLoading, meta } = useCrudQuery<T>({
        endpoint: config.apiEndpoint,
        queryKey: config.queryKey,
        entityName: config.entityName,
        toastEntityName: config.toastEntityName,
        pagination,
        filters,
    });

    useEffect(() => {
        if (consumedDraftPrefill !== null) {
            setActiveDraftPrefill(consumedDraftPrefill);
            setSelectedItem(null);
            setIsFormOpen(true);
        }
    }, [consumedDraftPrefill]);

    // Event handlers
    const handleAdd = useCallback(() => {
        setSelectedItem(null);
        setActiveDraftPrefill(null);
        setIsFormOpen(true);
    }, []);

    const handleEdit = useCallback(
        (item: T) => {
            const identifierKey = config.identifierKey || 'id';
            const id = (item as Record<string, unknown>)[identifierKey];

            if (
                !config.loadDetailOnEdit ||
                (typeof id !== 'string' && typeof id !== 'number')
            ) {
                setSelectedItem(item);
                setIsFormOpen(true);
                return;
            }

            void axios
                .get(`${config.apiEndpoint}/${id}`)
                .then((response) => {
                    setSelectedItem(
                        (response.data?.data ?? response.data) as T,
                    );
                    setIsFormOpen(true);
                })
                .catch((error: unknown) => {
                    handleApiError(
                        error,
                        config.detailLoadErrorMessage ?? config.entityName,
                    );
                });
        },
        [
            config.apiEndpoint,
            config.identifierKey,
            config.loadDetailOnEdit,
            config.detailLoadErrorMessage,
            config.entityName,
        ],
    );

    const handleDelete = useCallback((item: T) => {
        setItemToDelete(item);
    }, []);

    const offlineOperation = useOfflineOperation<unknown>();
    const { t } = useOptionalTranslation();

    const handleFormSubmit = useCallback(
        (data: FormData) => {
            const identifierKey = config.identifierKey || 'id';
            if (selectedItem) {
                const selectedItemRecord = selectedItem as Record<
                    string,
                    unknown
                >;
                const operation = config.resolveOfflineOperation?.(
                    data,
                    selectedItem,
                );
                if (operation) {
                    const documentId = selectedItemRecord[identifierKey] as
                        | string
                        | number;
                    void offlineOperation
                        .run({
                            operation,
                            documentId,
                            body: data,
                            expectedUpdatedAt: readUpdatedAt(selectedItem),
                        })
                        .then((result) => {
                            if (result.queued) {
                                toast.info(
                                    translateOr(
                                        t,
                                        'crud_toast.queued_offline',
                                        `${config.entityName} saved offline. It will sync when you are back online.`,
                                        { entity: config.entityName },
                                    ),
                                );
                            } else {
                                toast.success(
                                    translateOr(
                                        t,
                                        'crud_toast.updated',
                                        `${config.entityName} updated successfully`,
                                        { entity: config.entityName },
                                    ),
                                );
                            }
                            setIsFormOpen(false);
                            setSelectedItem(null);
                            config.onUpdateSuccess?.();
                        })
                        .catch((error: unknown) => {
                            if (error instanceof OfflineOperationBlockedError) {
                                toast.error(
                                    translateOr(
                                        t,
                                        'offline.blocked_online_only',
                                        'This action needs an internet connection. Connect and try again.',
                                    ),
                                );
                                return;
                            }
                            const parsed = handleApiError(
                                error,
                                `Failed to update ${config.entityName}`,
                            );
                            config.onError?.(parsed);
                        });
                    return;
                }
                updateMutation.mutate(
                    {
                        id: selectedItemRecord[identifierKey] as
                            | string
                            | number,
                        data,
                    },
                    {
                        onSuccess: () => {
                            setIsFormOpen(false);
                            setSelectedItem(null);
                            config.onUpdateSuccess?.();
                        },
                    },
                );
            } else {
                createMutation.mutate(data, {
                    onSuccess: () => {
                        setIsFormOpen(false);
                        setSelectedItem(null);
                        setActiveDraftPrefill(null);
                        config.onCreateSuccess?.();
                    },
                });
            }
        },
        [
            selectedItem,
            updateMutation,
            createMutation,
            offlineOperation,
            config,
            t,
        ],
    );

    const handleDeleteConfirm = useCallback(() => {
        const identifierKey = config.identifierKey || 'id';
        if (itemToDelete) {
            const itemToDeleteRecord = itemToDelete as Record<string, unknown>;
            deleteMutation.mutate(
                itemToDeleteRecord[identifierKey] as string | number,
                {
                    onSuccess: () => {
                        setItemToDelete(null);
                        config.onDeleteSuccess?.();
                    },
                },
            );
        }
    }, [itemToDelete, deleteMutation, config]);

    const handleDeleteCancel = useCallback(() => {
        setItemToDelete(null);
    }, []);

    const handleFormClose = useCallback((open: boolean) => {
        setIsFormOpen(open);
        if (!open) {
            setSelectedItem(null);
            setActiveDraftPrefill(null);
        }
    }, []);

    const handleView = useCallback((item: T) => {
        setViewItem(item);
        setIsViewModalOpen(true);
    }, []);

    const handleViewClose = useCallback(() => {
        setIsViewModalOpen(false);
        setViewItem(null);
    }, []);

    // Memoize expensive computations
    const getDeleteMessage = useMemo(
        () =>
            config.getDeleteMessage ||
            ((item: T) => {
                const name =
                    (item as { name?: string }).name ||
                    `this ${config.entityName.toLowerCase()}`;
                return `This action cannot be undone. This will permanently delete ${name}'s ${config.entityName.toLowerCase()} record.`;
            }),
        [config.getDeleteMessage, config.entityName],
    );

    const tablePagination = useMemo(
        () => ({
            page: meta.current_page,
            per_page: meta.per_page,
            total: meta.total,
            last_page: meta.last_page,
            from: meta.from ?? 0,
            to: meta.to ?? 0,
        }),
        [
            meta.current_page,
            meta.per_page,
            meta.total,
            meta.last_page,
            meta.from,
            meta.to,
        ],
    );

    const filterValue = useMemo(
        () => (filters as { search?: string }).search || '',
        [filters],
    );

    return {
        // State
        isFormOpen,
        selectedItem,
        draftPrefill: activeDraftPrefill,
        itemToDelete,
        isViewModalOpen,
        viewItem,

        // Data and loading states
        data,
        isLoading,
        meta,

        // Filters and pagination
        filters,
        pagination,
        filterValue,

        // Mutation states
        isCreating: createMutation.isPending,
        isUpdating: updateMutation.isPending || offlineOperation.isPending,
        isDeleting: deleteMutation.isPending,

        // Computed values
        tablePagination,
        getDeleteMessage,

        // Actions
        handleAdd,
        handleEdit,
        handleDelete,
        handleFormSubmit,
        handleDeleteConfirm,
        handleDeleteCancel,
        handleFormClose,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
        resetFilters,
        handleView,
        handleViewClose,
    };
}

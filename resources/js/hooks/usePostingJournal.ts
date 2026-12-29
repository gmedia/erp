'use client';

import { useCrudQuery } from '@/hooks/useCrudQuery';
import axiosInstance from '@/lib/axios';
import { JournalEntry } from '@/types/journal-entry';
import { useHookToast } from '@/utils/i18nFallback';
import { useQueryClient } from '@tanstack/react-query';
import axios from 'axios';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

type CheckboxCheckedState = boolean | 'indeterminate';

export function usePostingJournal() {
    const queryClient = useQueryClient();
    const tToast = useHookToast();

    const [pagination, setPagination] = useState({ page: 1, per_page: 15 });
    const [filters, setFilters] = useState<Record<string, string | undefined>>(
        {},
    );
    const [searchQuery, setSearchQuery] = useState('');

    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    const [isPosting, setIsPosting] = useState(false);
    // Nilai pencarian yang sudah benar-benar diterapkan. Dipakai agar efek
    // debounce tidak mereset halaman dan menghapus pilihan pada render awal
    // (saat `searchQuery` masih kosong), yang membuat tombol posting sempat
    // aktif lalu kembali nonaktif 300 ms kemudian.
    const appliedSearchRef = useRef<string | undefined>(undefined);

    const { data, meta, isLoading, refetch } = useCrudQuery<JournalEntry>({
        endpoint: '/api/posting-journals',
        queryKey: ['posting-journals'],
        entityName: 'Draft Journals',
        pagination,
        filters,
    });

    const dataIds = useMemo(() => new Set(data.map((d) => d.id)), [data]);

    useEffect(() => {
        if (isLoading) return;
        setSelectedIds((prev) => prev.filter((id) => dataIds.has(id)));
    }, [dataIds, isLoading]);

    useEffect(() => {
        const trimmed = searchQuery.trim();
        const nextSearch = trimmed.length > 0 ? trimmed : undefined;

        if (nextSearch === appliedSearchRef.current) {
            return;
        }

        const timeout = setTimeout(() => {
            appliedSearchRef.current = nextSearch;
            setFilters((prev) => ({
                ...prev,
                search: nextSearch,
            }));
            setPagination((prev) => ({ ...prev, page: 1 }));
            setSelectedIds([]);
        }, 300);

        return () => clearTimeout(timeout);
    }, [searchQuery]);

    const toggleSelection = (id: number) => {
        setSelectedIds((prev) =>
            prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id],
        );
    };

    const selectAll = (checked: CheckboxCheckedState) => {
        if (checked === true) {
            setSelectedIds(data.map((item) => item.id));
        } else {
            setSelectedIds([]);
        }
    };

    const clearSelection = () => setSelectedIds([]);

    const setPage = (page: number) => {
        setPagination((prev) => ({ ...prev, page }));
        setSelectedIds([]);
    };

    const setPerPage = (per_page: number) => {
        setPagination({ page: 1, per_page });
        setSelectedIds([]);
    };

    const postSelected = async () => {
        if (selectedIds.length === 0) return;

        setIsPosting(true);
        try {
            const response = await axiosInstance.post(
                '/api/posting-journals/post',
                {
                    ids: selectedIds,
                },
            );

            toast.success(response.data.message);
            setSelectedIds([]);
            void queryClient.invalidateQueries({
                queryKey: ['posting-journals'],
            });
            void refetch();
        } catch (error: unknown) {
            if (axios.isAxiosError(error)) {
                const message =
                    error.response?.data?.message ||
                    tToast('post_journals_failed', 'Failed to post journals');
                toast.error(message);
            } else {
                toast.error(
                    tToast('unexpected_error', 'An unexpected error occurred'),
                );
            }
        } finally {
            setIsPosting(false);
        }
    };

    const applyFilters = (
        next: Record<string, string | number | undefined>,
    ) => {
        setFilters((prev) => ({
            search: prev.search,
            start_date: next.start_date ? String(next.start_date) : undefined,
            end_date: next.end_date ? String(next.end_date) : undefined,
        }));
        setPagination((prev) => ({ ...prev, page: 1 }));
        setSelectedIds([]);
    };

    const handleSearch = (query: string) => {
        setSearchQuery(query);
    };

    return {
        data,
        meta,
        isLoading,
        pagination,
        filters,
        searchQuery,
        selectedIds,
        toggleSelection,
        selectAll,
        clearSelection,
        postSelected,
        isPosting,
        applyFilters,
        handleSearch,
        setPage,
        setPerPage,
        refetch,
    };
}

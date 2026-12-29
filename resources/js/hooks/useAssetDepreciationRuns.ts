import { useOptionalTranslation } from '@/contexts/i18n-context';
import { useCrudQuery } from '@/hooks/useCrudQuery';
import axiosInstance from '@/lib/axios';
import { AssetDepreciationRun } from '@/types/asset-depreciation-run';
import { useQueryClient } from '@tanstack/react-query';
import axios from 'axios';
import { useState } from 'react';
import { toast } from 'sonner';

function translateOr(
    t: (key: string) => string,
    key: string,
    fallback: string,
): string {
    const translated = t(key);

    return translated === key ? fallback : translated;
}

export function useAssetDepreciationRuns() {
    const queryClient = useQueryClient();
    const { t } = useOptionalTranslation();
    const tToast = (key: string, fallback: string) =>
        translateOr(t, `asset_depreciation_runs_toast.${key}`, fallback);
    const tErrorUnexpected = () =>
        translateOr(t, 'api_error.unexpected', 'An unexpected error occurred');

    const [pagination, setPagination] = useState({ page: 1, per_page: 15 });
    const [filters, setFilters] = useState<Record<string, string | undefined>>(
        {},
    );

    const [isCalculating, setIsCalculating] = useState(false);
    const [isPosting, setIsPosting] = useState<string | null>(null);
    const [isVoiding, setIsVoiding] = useState<string | null>(null);

    const { data, meta, isLoading, refetch } =
        useCrudQuery<AssetDepreciationRun>({
            endpoint: '/api/asset-depreciation-runs',
            queryKey: ['asset-depreciation-runs'],
            entityName: 'Depreciation Runs',
            pagination,
            filters,
        });

    const setPage = (page: number) => {
        setPagination((prev) => ({ ...prev, page }));
    };

    const setPerPage = (per_page: number) => {
        setPagination({ page: 1, per_page });
    };

    const applyFilters = (
        next: Record<string, string | number | undefined>,
    ) => {
        setFilters({
            fiscal_year_id: next.fiscal_year_id
                ? String(next.fiscal_year_id)
                : undefined,
            status: next.status ? String(next.status) : undefined,
        });
        setPagination((prev) => ({ ...prev, page: 1 }));
    };

    const calculateDepreciation = async (formData: {
        fiscal_year_id: number;
        period_start: string;
        period_end: string;
    }) => {
        setIsCalculating(true);
        try {
            const response = await axiosInstance.post(
                '/api/asset-depreciation-runs/calculate',
                formData,
            );
            toast.success(response.data.message);
            void queryClient.invalidateQueries({
                queryKey: ['asset-depreciation-runs'],
            });
            void refetch();
            return true;
        } catch (error: unknown) {
            if (axios.isAxiosError(error)) {
                const message =
                    error.response?.data?.message ||
                    tToast(
                        'calculate_failed',
                        'Failed to calculate depreciation',
                    );
                if (error.response?.data?.errors) {
                    return { errors: error.response.data.errors };
                }
                toast.error(message);
            } else {
                toast.error(tErrorUnexpected());
            }
            return false;
        } finally {
            setIsCalculating(false);
        }
    };

    const postToJournal = async (ulid: string) => {
        setIsPosting(ulid);
        try {
            const response = await axiosInstance.post(
                `/api/asset-depreciation-runs/${ulid}/post`,
            );
            toast.success(response.data.message);
            void queryClient.invalidateQueries({
                queryKey: ['asset-depreciation-runs'],
            });
            void refetch();
        } catch (error: unknown) {
            if (axios.isAxiosError(error)) {
                const message =
                    error.response?.data?.message ||
                    tToast('post_failed', 'Failed to post to journal');
                toast.error(message);
            } else {
                toast.error(tErrorUnexpected());
            }
        } finally {
            setIsPosting(null);
        }
    };

    const voidRun = async (ulid: string) => {
        setIsVoiding(ulid);
        try {
            const response = await axiosInstance.post(
                `/api/asset-depreciation-runs/${ulid}/void`,
            );
            toast.success(response.data.message);
            void queryClient.invalidateQueries({
                queryKey: ['asset-depreciation-runs'],
            });
            void refetch();
            return true;
        } catch (error: unknown) {
            if (axios.isAxiosError(error)) {
                const message =
                    error.response?.data?.errors?.status?.[0] ||
                    error.response?.data?.message ||
                    tToast('void_failed', 'Failed to void depreciation run');
                toast.error(message);
            } else {
                toast.error(tErrorUnexpected());
            }
            return false;
        } finally {
            setIsVoiding(null);
        }
    };

    return {
        data,
        meta,
        isLoading,
        pagination,
        filters,
        isCalculating,
        isPosting,
        isVoiding,
        setPage,
        setPerPage,
        applyFilters,
        calculateDepreciation,
        postToJournal,
        voidRun,
        refetch,
    };
}

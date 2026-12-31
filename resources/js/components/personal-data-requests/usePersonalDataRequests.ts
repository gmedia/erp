'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleBlobApiError } from '@/utils/blobError';
import { downloadBlob } from '@/utils/downloadBlob';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    isOpen,
    PERSONAL_DATA_ENDPOINT,
    PERSONAL_DATA_QUERY_KEY,
    type DeletionPreview,
    type PersonalDataRequest,
    type StepAction,
} from './types';

export function useDeletionPreview(request: PersonalDataRequest | undefined) {
    return useQuery<DeletionPreview>({
        queryKey: [...PERSONAL_DATA_QUERY_KEY, 'preview', request?.ulid],
        enabled:
            request !== undefined &&
            request.type === 'deletion' &&
            isOpen(request),
        queryFn: async () => {
            const response = await axios.get<{ data: DeletionPreview }>(
                `${PERSONAL_DATA_ENDPOINT}/${request?.ulid}/preview`,
            );

            return response.data.data;
        },
    });
}

export function usePersonalDataRequestMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: PERSONAL_DATA_QUERY_KEY });

    // Endpoint preview menolak status tertutup; jangan refetch/await preview setelah permintaan selesai/ditolak.
    const refreshAfterChange = async (
        ulid: string,
        updated: PersonalDataRequest,
    ) => {
        queryClient.setQueryData(
            [...PERSONAL_DATA_QUERY_KEY, 'detail', ulid],
            updated,
        );

        const tasks = [
            queryClient.invalidateQueries({
                queryKey: PERSONAL_DATA_QUERY_KEY,
                predicate: (query) => query.queryKey[1] !== 'preview',
            }),
        ];
        if (isOpen(updated)) {
            tasks.push(
                queryClient.invalidateQueries({
                    queryKey: [...PERSONAL_DATA_QUERY_KEY, 'preview', ulid],
                }),
            );
        }

        await Promise.all(tasks);
    };

    const create = useMutation({
        mutationFn: (payload: Record<string, unknown>) =>
            axios.post(PERSONAL_DATA_ENDPOINT, payload),
        onSuccess: async () => {
            toast.success(t('personal_data.toast.created'));
            await refresh();
        },
    });

    const step = useMutation({
        mutationFn: ({
            ulid,
            action,
            payload,
        }: {
            ulid: string;
            action: StepAction;
            payload: Record<string, unknown>;
        }) =>
            axios.post<{ data: PersonalDataRequest }>(
                `${PERSONAL_DATA_ENDPOINT}/${ulid}/${action}`,
                payload,
            ),
        onSuccess: async (response, { ulid }) => {
            toast.success(t('personal_data.toast.updated'));
            await refreshAfterChange(ulid, response.data.data);
        },
    });

    const execute = useMutation({
        mutationFn: (ulid: string) =>
            axios.post<{ data: PersonalDataRequest }>(
                `${PERSONAL_DATA_ENDPOINT}/${ulid}/execute`,
            ),
        onSuccess: async (response, ulid) => {
            toast.success(t('personal_data.toast.executed'));
            await refreshAfterChange(ulid, response.data.data);
        },
        onError: (error) =>
            handleApiError(error, t('personal_data.toast.failed')),
    });

    const download = useMutation({
        mutationFn: async ({
            request,
            kind,
        }: {
            request: PersonalDataRequest;
            kind: 'export' | 'pdf';
        }) => {
            const url = `${PERSONAL_DATA_ENDPOINT}/${request.ulid}/${kind}`;
            const response = await axios.request<Blob>({
                url,
                method: kind === 'export' ? 'POST' : 'GET',
                responseType: 'blob',
            });
            const extension = kind === 'export' ? 'xlsx' : 'pdf';

            downloadBlob(
                response.data,
                `${request.request_number}.${extension}`,
            );
        },
        onSuccess: refresh,
        onError: (error) =>
            handleBlobApiError(error, t('personal_data.toast.failed')),
    });

    return { create, step, execute, download };
}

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
            axios.post(`${PERSONAL_DATA_ENDPOINT}/${ulid}/${action}`, payload),
        onSuccess: async () => {
            toast.success(t('personal_data.toast.updated'));
            await refresh();
        },
    });

    const execute = useMutation({
        mutationFn: (ulid: string) =>
            axios.post(`${PERSONAL_DATA_ENDPOINT}/${ulid}/execute`),
        onSuccess: async () => {
            toast.success(t('personal_data.toast.executed'));
            await refresh();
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

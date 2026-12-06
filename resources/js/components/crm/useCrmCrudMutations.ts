'use client';

import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';

type CrmCrudMessages = {
    created: string;
    updated: string;
    deleted: string;
    saveFailed: string;
    deleteFailed: string;
};

type CrmCrudOptions<TValues, TItem extends { ulid: string }> = {
    endpoint: string;
    queryKey: string;
    messages: CrmCrudMessages;
    buildPayload: (values: TValues, isCreate: boolean) => object;
    onSaved: () => void;
    onDeleted: () => void;
    editing: TItem | null;
};

/** Simpan (tambah/ubah) dan hapus untuk entitas CRM; URL memakai `ulid`, payload memakai FK numerik. */
export function useCrmCrudMutations<TValues, TItem extends { ulid: string }>({
    endpoint,
    queryKey,
    messages,
    buildPayload,
    onSaved,
    onDeleted,
    editing,
}: Readonly<CrmCrudOptions<TValues, TItem>>) {
    const queryClient = useQueryClient();

    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: [queryKey] });

    const saveMutation = useMutation({
        mutationFn: async (values: TValues) => {
            const isCreate = !editing;
            const payload = buildPayload(values, isCreate);

            return isCreate
                ? axios.post(endpoint, payload)
                : axios.put(`${endpoint}/${editing?.ulid}`, payload);
        },
        onSuccess: () => {
            toast.success(editing ? messages.updated : messages.created);
            onSaved();
            void refresh();
        },
        onError: (error) => {
            handleApiError(error, messages.saveFailed);
        },
    });

    const deleteMutation = useMutation({
        mutationFn: async (item: TItem) =>
            axios.delete(`${endpoint}/${item.ulid}`),
        onSuccess: () => {
            toast.success(messages.deleted);
            onDeleted();
            void refresh();
        },
        onError: (error) => {
            handleApiError(error, messages.deleteFailed);
        },
    });

    return { saveMutation, deleteMutation };
}

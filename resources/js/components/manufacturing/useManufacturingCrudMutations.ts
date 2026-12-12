'use client';

import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

export function useManufacturingCrudMutations<T extends { ulid: string }>({
    resource,
    queryKey,
    editing,
    savedMessage,
    deletedMessage,
    onSaved,
    onDeleted,
}: Readonly<{
    resource: string;
    queryKey: string[];
    editing: T | null;
    savedMessage: string;
    deletedMessage: string;
    onSaved?: () => void;
    onDeleted?: () => void;
}>) {
    const queryClient = useQueryClient();

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey });
    };

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post(`/api/${resource}`, payload);
            } else {
                await axios.put(`/api/${resource}/${editing.ulid}`, payload);
            }
        },
        onSuccess: () => {
            toast.success(savedMessage);
            onSaved?.();
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: T) => {
            await axios.delete(`/api/${resource}/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(deletedMessage);
            onDeleted?.();
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    return { saveMutation, deleteMutation };
}

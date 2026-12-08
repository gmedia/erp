'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { ProductionOrderItem } from '@/types/manufacturing-production-order';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import type { FieldValues, UseFormReturn } from 'react-hook-form';
import { toast } from 'sonner';
import {
    PRODUCTION_ORDER_QUERY_KEY,
    productionOrderPath,
} from './production-order-helpers';

/**
 * Kirim aksi posting perintah produksi (issue/complete/reverse): galat API tampil inline di dialog,
 * galat per-field dipetakan ke form, sukses menyegarkan daftar dan menutup dialog.
 */
export function usePostOrderAction<TForm extends FieldValues>(
    order: ProductionOrderItem,
    action: 'issue' | 'complete' | 'reverse',
    form: UseFormReturn<TForm>,
    onDone: () => void,
) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [saving, setSaving] = useState(false);
    const [apiError, setApiError] = useState<string | null>(null);

    const submit = async (payload: Record<string, unknown>) => {
        setSaving(true);
        setApiError(null);
        try {
            await axiosInstance.post(
                productionOrderPath(order, action),
                payload,
            );
            await queryClient.invalidateQueries({
                queryKey: PRODUCTION_ORDER_QUERY_KEY,
            });
            toast.success(t(`page.production_orders.toast.${action}_success`));
            onDone();
        } catch (error: unknown) {
            setApiError(parseApiError(error).message);
            for (const [field, message] of Object.entries(
                mapFirstValidationErrors(error),
            )) {
                form.setError(field as never, { message });
            }
        } finally {
            setSaving(false);
        }
    };

    return { saving, apiError, submit };
}

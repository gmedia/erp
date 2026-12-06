'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import {
    type NotaReturFormData,
    type ReplaceTaxInvoiceFormData,
    type TaxInvoice,
} from '@/types/tax';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation, useQueryClient } from '@tanstack/react-query';

const TAX_INVOICES_KEY = ['tax-invoices'];

export type TaxInvoiceActionName = 'ready' | 'cancel';

interface TaxInvoiceActionVariables {
    ulid: string;
    action: TaxInvoiceActionName;
}

interface ReplaceVariables {
    ulid: string;
    payload: ReplaceTaxInvoiceFormData;
}

interface NotaReturVariables {
    ulid: string;
    payload: NotaReturFormData;
}

export function useTaxInvoiceActions(onSuccess?: () => void) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: TAX_INVOICES_KEY });
        onSuccess?.();
    };

    const onError =
        (fallbackKey: string, fallback: string) => (error: Error) => {
            handleApiError(error, translateOr(t, fallbackKey, fallback));
        };

    const transition = useMutation<
        TaxInvoice,
        Error,
        TaxInvoiceActionVariables
    >({
        mutationFn: async ({ ulid, action }) => {
            const response = await axios.post(
                `/api/tax-invoices/${ulid}/${action}`,
            );

            return response.data.data as TaxInvoice;
        },
        onSuccess: invalidate,
        onError: onError(
            'tax_invoices.action_failed',
            'Failed to update the tax invoice.',
        ),
    });

    const replace = useMutation<TaxInvoice, Error, ReplaceVariables>({
        mutationFn: async ({ ulid, payload }) => {
            const response = await axios.post(
                `/api/tax-invoices/${ulid}/replace`,
                payload,
            );

            return response.data.data as TaxInvoice;
        },
        onSuccess: invalidate,
        onError: onError(
            'tax_invoices.action_failed',
            'Failed to update the tax invoice.',
        ),
    });

    const notaRetur = useMutation<TaxInvoice, Error, NotaReturVariables>({
        mutationFn: async ({ ulid, payload }) => {
            const response = await axios.post(
                `/api/tax-invoices/${ulid}/nota-retur`,
                payload,
            );

            return response.data.data as TaxInvoice;
        },
        onSuccess: invalidate,
        onError: onError(
            'tax_invoices.action_failed',
            'Failed to update the tax invoice.',
        ),
    });

    return { transition, replace, notaRetur };
}

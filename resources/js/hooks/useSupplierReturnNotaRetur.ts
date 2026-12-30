'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import {
    type PurchaseNotaReturFormData,
    type SupplierReturnNotaRetur,
    type TaxInvoice,
} from '@/types/tax';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

const notaReturKey = (ulid: string) => ['supplier-return-nota-retur', ulid];

export function useSupplierReturnNotaRetur(ulid: string) {
    return useQuery<SupplierReturnNotaRetur>({
        queryKey: notaReturKey(ulid),
        queryFn: async () => {
            const response = await axios.get(
                `/api/supplier-returns/${ulid}/nota-retur`,
            );

            return response.data.data as SupplierReturnNotaRetur;
        },
    });
}

export function useCreatePurchaseNotaRetur(
    ulid: string,
    onSuccess: () => void,
) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return useMutation<TaxInvoice, Error, PurchaseNotaReturFormData>({
        mutationFn: async (payload) => {
            const response = await axios.post(
                `/api/supplier-returns/${ulid}/nota-retur`,
                payload,
            );

            return response.data.data as TaxInvoice;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: notaReturKey(ulid),
            });
            void queryClient.invalidateQueries({ queryKey: ['tax-invoices'] });
            toast.success(t('purchase_nota_retur.create_success'));
            onSuccess();
        },
        onError: (error) => {
            handleApiError(error, t('purchase_nota_retur.create_failed'));
        },
    });
}

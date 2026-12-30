'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type Product, type ProductVariantOption } from '@/types/product';
import {
    handleApiError,
    mapFirstValidationErrors,
    parseApiError,
} from '@/utils/errorHandling';
import {
    keepPreviousData,
    useMutation,
    useQuery,
    useQueryClient,
} from '@tanstack/react-query';
import { toast } from 'sonner';

export interface ProductVariantDraft {
    base_name: string;
    options: ProductVariantOption[];
    /** Kosong bila produk sudah punya grup: kombinasinya sudah tersimpan. */
    source_values?: string[];
}

export interface ProductVariantRow {
    values: string[];
    code: string;
    name: string;
    /** Terisi bila kombinasi ini sudah menjadi produk. */
    product_ulid: string | null;
}

type CreatePayload = ProductVariantDraft & {
    variants: Array<{ values: string[]; code: string }>;
};

/** Detail produk beserta varian lainnya; ikut dimuat ulang saat `['products']` di-invalidate. */
export function useProductDetail(product: Product | null) {
    return useQuery<Product>({
        queryKey: ['products', 'detail', product?.ulid],
        enabled: product !== null,
        queryFn: async () =>
            (await axios.get(`/api/products/${product?.ulid}`)).data.data,
    });
}

/** Daftar kombinasi dengan nama dan kode usulan dari server; `draft` null = isian belum lengkap. */
export function useProductVariantPreview(
    productUlid: string,
    draft: ProductVariantDraft | null,
) {
    return useQuery<ProductVariantRow[]>({
        queryKey: ['product-variant-preview', productUlid, draft],
        enabled: draft !== null,
        retry: false,
        gcTime: 0,
        placeholderData: keepPreviousData,
        queryFn: async ({ signal }) =>
            (
                await axios.post(
                    `/api/products/${productUlid}/variants/preview`,
                    draft,
                    { signal },
                )
            ).data.data,
    });
}

export function useCreateProductVariants(
    productUlid: string,
    onSaved: () => void,
    onFieldErrors: (
        errors: Record<string, string>,
        variants: CreatePayload['variants'],
    ) => void,
) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async (payload: CreatePayload): Promise<number> =>
            (await axios.post(`/api/products/${productUlid}/variants`, payload))
                .data.meta.created_count,
        onSuccess: (count) => {
            void queryClient.invalidateQueries({ queryKey: ['products'] });
            toast.success(
                t('products.variant_saved', { count: String(count) }),
            );
            onSaved();
        },
        onError: (error, payload) => {
            onFieldErrors(mapFirstValidationErrors(error), payload.variants);
            // Pesan server ikut ditampilkan untuk 409 (kode baru saja dipakai produk lain).
            handleApiError(error, parseApiError(error).message);
        },
    });
}

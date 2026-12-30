'use client';

import axiosInstance from '@/lib/axios';
import { useCallback } from 'react';

export type ResolvedSalesPrice = {
    unit_price: string;
    price_source: 'price_list' | 'catalog_default' | 'manual_override';
    /** Dari price list; diteruskan ke item agar PPN tidak dihitung dua kali. */
    is_tax_inclusive: boolean;
};

type ResolveParams = {
    productId: string;
    /** Satuan baris; jumlah dan harga hasil memakai satuan ini. */
    unitId?: string;
    branchId: string;
    customerCategoryId?: string;
    transactionDate: string;
    quantity: number;
};

/**
 * Mengambil harga satuan dari `GET /api/product-prices/resolve` (ResolveProductPriceAction).
 * Mengembalikan null bila produk/cabang belum lengkap atau permintaan gagal, agar pemanggil
 * tetap membiarkan pengguna mengisi harga secara manual.
 */
export function useResolveSalesQuotationPrice() {
    return useCallback(
        async (params: ResolveParams): Promise<ResolvedSalesPrice | null> => {
            if (!params.productId || params.quantity <= 0) {
                return null;
            }

            try {
                const response = await axiosInstance.get<{
                    data: ResolvedSalesPrice;
                }>('/api/product-prices/resolve', {
                    params: {
                        product_id: params.productId,
                        unit_id: params.unitId || undefined,
                        branch_id: params.branchId || undefined,
                        customer_category_id:
                            params.customerCategoryId || undefined,
                        transaction_date: params.transactionDate,
                        quantity: params.quantity,
                    },
                });

                return response.data.data;
            } catch {
                return null;
            }
        },
        [],
    );
}

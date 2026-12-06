'use client';

import { useEffect, useState } from 'react';

import {
    customerCategoryIdOf,
    type SalesDocumentCustomerCarrier,
} from '@/components/sales/sales-document-helpers';
import { useTranslation } from '@/contexts/i18n-context';

/**
 * Terjemahan dengan fallback bahasa Inggris bila key belum tersedia.
 * Dipakai form dialog (`form_fields.<module>.*`) dan row actions (`page.<module>.*`).
 */
export function useFallbackTranslator() {
    const { t } = useTranslation();

    return (key: string, fallback: string, params?: Record<string, string>) => {
        const translated = t(key, params);

        return translated === key ? fallback : translated;
    };
}

/**
 * Kategori pelanggan yang ikut dikirim ke item dialog. Disinkronkan ulang
 * saat dokumen aktif atau dialog dibuka.
 */
export function useCustomerCategoryState(
    active: SalesDocumentCustomerCarrier | null | undefined,
    open: boolean,
) {
    const [customerCategoryId, setCustomerCategoryId] = useState(
        customerCategoryIdOf(active),
    );

    useEffect(() => {
        setCustomerCategoryId(customerCategoryIdOf(active));
    }, [active, open]);

    return { customerCategoryId, setCustomerCategoryId };
}

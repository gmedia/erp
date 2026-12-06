'use client';

import { useEffect, useState } from 'react';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { EntityFormItemSectionHeader } from '@/components/common/EntityFormItemTable';
import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    StatusRowActions,
    type RowActionHandlers,
} from '@/components/common/StatusRowActions';
import {
    TransactionLineItemsTable,
    type TransactionLineItem,
} from '@/components/common/TransactionLineItemsTable';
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

/**
 * Bagian item form dokumen penjualan: header "tambah item" + tabel baris.
 * Dipakai bersama oleh form Pesanan dan Penawaran.
 */
export function SalesDocumentItemsSection<T extends TransactionLineItem>({
    title,
    items,
    onAddItem,
    onEditItem,
    onRemoveItem,
}: Readonly<{
    title: string;
    items: T[];
    onAddItem: () => void;
    onEditItem: (index: number) => void;
    onRemoveItem: (index: number) => void;
}>) {
    return (
        <>
            <EntityFormItemSectionHeader title={title} onAddItem={onAddItem} />

            <TransactionLineItemsTable
                items={items}
                includeDiscount
                onEdit={onEditItem}
                onRemove={onRemoveItem}
            />
        </>
    );
}

/**
 * Menu baris dokumen penjualan: aksi status + edit/hapus hanya untuk draft.
 * Dipakai bersama oleh baris Pesanan dan Penawaran.
 */
export function SalesDocumentRowStatusActions<
    T extends { id: number | string; status: string },
    A extends string,
>({
    props,
    actions,
    run,
    processing,
    processingLabel,
}: Readonly<{
    props: Readonly<RowActionHandlers<T>>;
    actions: StatusActionConfig<A>[];
    run: (item: T, action: A) => Promise<boolean>;
    processing: boolean;
    processingLabel: string;
}>) {
    const isDraft = props.item.status === 'draft';

    return (
        <StatusRowActions
            {...props}
            onEdit={isDraft ? props.onEdit : undefined}
            onDelete={isDraft ? props.onDelete : undefined}
            actions={actions}
            run={run}
            processing={processing}
            processingLabel={processingLabel}
        />
    );
}

/**
 * Pilihan pelanggan + cabang pada form dokumen penjualan. Pelanggan memicu
 * `onCustomerSelect` agar kategori pelanggan ikut diperbarui.
 */
export function SalesDocumentCustomerBranchFields({
    customerLabel,
    customerPlaceholder,
    customerInitialLabel,
    branchLabel,
    branchPlaceholder,
    branchInitialLabel,
    onCustomerSelect,
}: Readonly<{
    customerLabel: string;
    customerPlaceholder: string;
    customerInitialLabel?: string;
    branchLabel: string;
    branchPlaceholder: string;
    branchInitialLabel?: string;
    onCustomerSelect: (
        customer: SalesDocumentCustomerCarrier['customer'],
    ) => void;
}>) {
    return (
        <>
            <AsyncSelectField
                name="customer_id"
                label={customerLabel}
                placeholder={customerPlaceholder}
                url="/api/customers"
                initialLabel={customerInitialLabel}
                onItemSelect={(customer) => {
                    onCustomerSelect(customer);
                }}
            />
            <AsyncSelectField
                name="branch_id"
                label={branchLabel}
                placeholder={branchPlaceholder}
                url="/api/branches"
                initialLabel={branchInitialLabel}
            />
        </>
    );
}

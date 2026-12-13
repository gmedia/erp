'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useMemo } from 'react';
import { useForm, type Resolver } from 'react-hook-form';

import { InputField } from '@/components/common/InputField';
import {
    ItemFormDialogShell,
    ItemNotesField,
    ItemProductUnitFields,
} from '@/components/common/ItemFormDialog';
import { useOptionalTranslation } from '@/contexts/i18n-context';
import {
    OfflineOperationBlockedError,
    useOfflineOperation,
} from '@/hooks/useOfflineOperation';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import { buildStocktakeSaveCountsPayload } from '@/lib/offline/operations';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import {
    inventoryStocktakeItemSchema,
    type InventoryStocktakeFormData,
} from '@/utils/schemas';
import { toast } from 'sonner';

type InventoryStocktakeItemFormData =
    InventoryStocktakeFormData['items'][number];

interface InventoryStocktakeItemFormDialogProps {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly item: InventoryStocktakeItemFormData | null;
    readonly onSave: (data: InventoryStocktakeItemFormData) => void;
    /** `ulid` stocktake induk; dipakai sebagai route key `/items`. Kosong = stocktake baru. */
    readonly documentUlid?: string | null;
    /** `updated_at` stocktake induk yang terakhir dilihat klien (`expected_updated_at`). */
    readonly expectedUpdatedAt?: string | null;
    /** Seluruh baris hitungan saat ini; `saveCounts` mengirim daftar lengkap (semantik replace). */
    readonly currentItems?: readonly InventoryStocktakeItemFormData[];
    /** Dipanggil setelah simpan online sukses dengan `updated_at` induk yang baru. */
    readonly onSaved?: (updatedAt: string | null) => void;
}

export function InventoryStocktakeItemFormDialog({
    open,
    onOpenChange,
    item,
    onSave,
    documentUlid = null,
    expectedUpdatedAt = null,
    currentItems = [],
    onSaved,
}: Readonly<InventoryStocktakeItemFormDialogProps>) {
    const offline = useOfflineOperation<{ updated_at?: string | null }>();
    const { t } = useOptionalTranslation();
    const defaultValues = useMemo<InventoryStocktakeItemFormData>(() => {
        if (!item) {
            return {
                product_id: '',
                product_label: '',
                unit_id: '',
                unit_label: '',
                system_quantity: 0,
                counted_quantity: 0,
                notes: '',
            };
        }

        return {
            product_id: item.product_id || '',
            product_label: item.product_label || '',
            unit_id: item.unit_id || '',
            unit_label: item.unit_label || '',
            system_quantity: Number(item.system_quantity || 0),
            counted_quantity:
                item.counted_quantity === null ||
                item.counted_quantity === undefined
                    ? 0
                    : Number(item.counted_quantity),
            notes: item.notes || '',
        };
    }, [item]);

    const form = useForm<
        InventoryStocktakeItemFormData,
        unknown,
        InventoryStocktakeItemFormData
    >({
        resolver: zodResolver(inventoryStocktakeItemSchema) as Resolver<
            InventoryStocktakeItemFormData,
            unknown,
            InventoryStocktakeItemFormData
        >,
        defaultValues,
    });

    useResetFormOnDefaultValues(form, defaultValues, { enabled: open });

    const handleSave = async (data: InventoryStocktakeItemFormData) => {
        const payload = buildStocktakeSaveCountsPayload(
            currentItems,
            data,
            expectedUpdatedAt,
        );
        if (!documentUlid || !payload) {
            onSave(data);
            return;
        }

        try {
            const result = await offline.run({
                operation: 'stocktake.saveCounts',
                documentId: documentUlid,
                body: payload,
                expectedUpdatedAt,
            });

            if (result.queued) {
                toast.info(
                    translateOr(
                        t,
                        'crud_toast.queued_offline',
                        'Count saved offline. It will sync when you are back online.',
                        { entity: 'Count' },
                    ),
                );
            } else {
                onSaved?.(result.data.updated_at ?? null);
            }
            onSave(data);
        } catch (error: unknown) {
            if (error instanceof OfflineOperationBlockedError) {
                toast.error(
                    translateOr(
                        t,
                        'offline.blocked_online_only',
                        'This action needs an internet connection. Connect and try again.',
                    ),
                );
                return;
            }
            handleApiError(error, 'Failed to save counts');
        }
    };

    return (
        <ItemFormDialogShell
            open={open}
            onOpenChange={onOpenChange}
            item={item}
            form={form}
            onSave={(data) => void handleSave(data)}
            itemDescription="inventory stocktake item"
        >
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                <ItemProductUnitFields
                    form={form}
                    open={open}
                    productInitialId={defaultValues.product_id}
                    productInitialLabel={defaultValues.product_label}
                    unitInitialId={defaultValues.unit_id}
                    unitInitialLabel={defaultValues.unit_label}
                />
                <InputField
                    name="system_quantity"
                    label={{
                        key: 'form_fields.inventory_stocktakes.item_system_quantity',
                        fallback: 'System Quantity',
                    }}
                    type="number"
                    min={0}
                    step="any"
                    placeholder="0"
                />
                <InputField
                    name="counted_quantity"
                    label={{
                        key: 'form_fields.inventory_stocktakes.item_counted_quantity',
                        fallback: 'Counted Quantity',
                    }}
                    hint="inventory.stocktake_counted"
                    type="number"
                    min={0}
                    step="any"
                    placeholder="0"
                />
            </div>

            <ItemNotesField />
        </ItemFormDialogShell>
    );
}

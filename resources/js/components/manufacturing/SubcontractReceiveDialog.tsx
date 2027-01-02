'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import type { SubcontractOrder } from '@/types/manufacturing-advanced';
import { useState } from 'react';

import {
    ManufacturingField,
    ManufacturingFormDialog,
    ManufacturingSection,
} from './manufacturing-ui';

type NamedOption = {
    id: number;
    name: string;
};

type BinOption = {
    id: number;
    code: string;
    name?: string | null;
};

type ReceiveItemState = {
    order_item_id: number;
    product_id: number;
    product_label: string;
    remaining: string;
    received_qty: string;
    scrap_qty: string;
    unit_cost: string;
};

function normalizeUnitCost(value: string): string {
    const trimmed = value.trim();

    if (trimmed === '') {
        return '0';
    }

    const parsed = Number(trimmed);

    return Number.isFinite(parsed) ? parsed.toFixed(2) : trimmed;
}

function todayIso(): string {
    const now = new Date();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');

    return `${now.getFullYear()}-${month}-${day}`;
}

export function SubcontractReceiveDialog({
    order,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    order: SubcontractOrder;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [warehouseId, setWarehouseId] = useState('');
    const [warehouseBinId, setWarehouseBinId] = useState('');
    const [receivedAt, setReceivedAt] = useState(todayIso());
    const [conversionCost, setConversionCost] = useState('0');
    const [items, setItems] = useState<ReceiveItemState[]>(() =>
        order.items.map((item) => ({
            order_item_id: item.id,
            product_id: item.product_id,
            product_label: `${item.product.code} — ${item.product.name}`,
            remaining: item.quantity_remaining,
            received_qty: '0',
            scrap_qty: '0',
            unit_cost: item.unit_cost,
        })),
    );

    const warehouseUrl =
        order.branch_id === null
            ? '/api/warehouses'
            : `/api/warehouses?branch_id=${order.branch_id}`;
    const binUrl =
        warehouseId === ''
            ? '/api/warehouse-bins'
            : `/api/warehouse-bins?warehouse_id=${warehouseId}`;

    const setItem = <K extends keyof ReceiveItemState>(
        index: number,
        key: K,
        value: ReceiveItemState[K],
    ) => {
        setItems((previous) =>
            previous.map((item, itemIndex) =>
                itemIndex === index ? { ...item, [key]: value } : item,
            ),
        );
    };

    const activeItems = items.filter(
        (item) => Number(item.received_qty) > 0 || Number(item.scrap_qty) > 0,
    );

    const canSubmit =
        warehouseId !== '' &&
        conversionCost.trim() !== '' &&
        activeItems.length > 0;

    const buildPayload = (): Record<string, unknown> => ({
        warehouse_id: Number(warehouseId),
        warehouse_bin_id: warehouseBinId === '' ? null : Number(warehouseBinId),
        received_at: receivedAt === '' ? undefined : receivedAt,
        conversion_cost: conversionCost.trim(),
        items: activeItems.map((item) => ({
            subcontract_order_item_id: item.order_item_id,
            product_id: item.product_id,
            received_qty: item.received_qty.trim() || '0',
            scrap_qty: item.scrap_qty.trim() || '0',
            unit_cost: normalizeUnitCost(item.unit_cost),
        })),
    });

    return (
        <ManufacturingFormDialog
            title={t('page.subcontract_orders.receive_title')}
            description={t('page.subcontract_orders.receive_description', {
                number: order.order_number,
            })}
            isSaving={isSaving}
            canSubmit={canSubmit}
            onClose={onClose}
            onSubmit={() => onSubmit(buildPayload())}
            size="lg"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <ManufacturingField
                    label={t('page.subcontract_orders.warehouse')}
                    htmlFor="subcontract-receive-warehouse"
                >
                    <AsyncSelect<NamedOption>
                        value={warehouseId}
                        onValueChange={(value) => {
                            setWarehouseId(value);
                            setWarehouseBinId('');
                        }}
                        url={warehouseUrl}
                        label={t('page.subcontract_orders.warehouse')}
                        labelFn={(warehouse) => warehouse.name}
                        placeholder={t(
                            'page.subcontract_orders.select_warehouse',
                        )}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.subcontract_orders.bin')}
                    htmlFor="subcontract-receive-bin"
                >
                    <AsyncSelect<BinOption>
                        value={warehouseBinId}
                        onValueChange={setWarehouseBinId}
                        url={binUrl}
                        label={t('page.subcontract_orders.bin')}
                        labelFn={(bin) =>
                            bin.name ? `${bin.code} — ${bin.name}` : bin.code
                        }
                        placeholder={t('page.subcontract_orders.no_bin')}
                        leadingOption={{
                            value: '',
                            label: t('page.subcontract_orders.no_bin'),
                        }}
                        disabled={warehouseId === ''}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.subcontract_orders.received_at')}
                >
                    <FilterDatePicker
                        value={receivedAt}
                        onChange={(event) => setReceivedAt(event.target.value)}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.subcontract_orders.conversion_cost')}
                    htmlFor="subcontract-receive-conversion-cost"
                >
                    <Input
                        id="subcontract-receive-conversion-cost"
                        inputMode="decimal"
                        value={conversionCost}
                        onChange={(event) =>
                            setConversionCost(event.target.value)
                        }
                    />
                </ManufacturingField>
            </div>

            <ManufacturingSection
                title={t('page.subcontract_orders.receive_items')}
                description={t('page.subcontract_orders.receive_items_hint')}
            >
                <div className="space-y-2">
                    {items.map((item, index) => (
                        <div
                            key={item.order_item_id}
                            className="grid gap-2 rounded-md border p-3 sm:grid-cols-12"
                        >
                            <div className="sm:col-span-5">
                                <div className="text-sm font-medium">
                                    {item.product_label}
                                </div>
                                <div className="text-xs text-muted-foreground">
                                    {t(
                                        'page.subcontract_orders.quantity_remaining',
                                    )}
                                    : {item.remaining}
                                </div>
                            </div>
                            <div className="sm:col-span-2">
                                <Input
                                    aria-label={t(
                                        'page.subcontract_orders.received_qty',
                                    )}
                                    inputMode="decimal"
                                    placeholder={t(
                                        'page.subcontract_orders.received_qty',
                                    )}
                                    value={item.received_qty}
                                    onChange={(event) =>
                                        setItem(
                                            index,
                                            'received_qty',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <Input
                                    aria-label={t(
                                        'page.subcontract_orders.scrap_qty',
                                    )}
                                    inputMode="decimal"
                                    placeholder={t(
                                        'page.subcontract_orders.scrap_qty',
                                    )}
                                    value={item.scrap_qty}
                                    onChange={(event) =>
                                        setItem(
                                            index,
                                            'scrap_qty',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="sm:col-span-3">
                                <Input
                                    aria-label={t(
                                        'page.subcontract_orders.unit_cost',
                                    )}
                                    inputMode="decimal"
                                    placeholder={t(
                                        'page.subcontract_orders.unit_cost',
                                    )}
                                    value={item.unit_cost}
                                    onChange={(event) =>
                                        setItem(
                                            index,
                                            'unit_cost',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                    ))}
                </div>
            </ManufacturingSection>
        </ManufacturingFormDialog>
    );
}

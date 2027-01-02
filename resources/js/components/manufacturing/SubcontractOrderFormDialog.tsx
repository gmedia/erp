'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import type { SubcontractOrder } from '@/types/manufacturing-advanced';
import { Plus, Trash2 } from 'lucide-react';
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

type CodedOption = NamedOption & {
    code: string;
};

type BomOption = {
    id: number;
    code: string;
    name: string;
};

type ProductionOrderOption = {
    id: number;
    order_number: string;
};

type ItemState = {
    key: string;
    product_id: string;
    quantity_sent: string;
    quantity_returned: string;
    quantity_scrap: string;
    unit_cost: string;
    notes: string;
};

type OrderFormState = {
    supplier_id: string;
    branch_id: string;
    bill_of_material_id: string;
    production_order_id: string;
    due_date: string;
    notes: string;
    items: ItemState[];
};

let itemKeySequence = 0;

function nextItemKey(): string {
    itemKeySequence += 1;

    return `subcontract-item-${itemKeySequence}`;
}

function emptyItem(): ItemState {
    return {
        key: nextItemKey(),
        product_id: '',
        quantity_sent: '',
        quantity_returned: '0',
        quantity_scrap: '0',
        unit_cost: '0',
        notes: '',
    };
}

function initialState(record: SubcontractOrder | null): OrderFormState {
    return {
        supplier_id: record === null ? '' : String(record.supplier_id),
        branch_id:
            record?.branch_id === null || record?.branch_id === undefined
                ? ''
                : String(record.branch_id),
        bill_of_material_id:
            record?.bill_of_material_id === null ||
            record?.bill_of_material_id === undefined
                ? ''
                : String(record.bill_of_material_id),
        production_order_id:
            record?.production_order_id === null ||
            record?.production_order_id === undefined
                ? ''
                : String(record.production_order_id),
        due_date: record?.due_date ?? '',
        notes: record?.notes ?? '',
        items:
            record === null || record.items.length === 0
                ? [emptyItem()]
                : record.items.map((item) => ({
                      key: nextItemKey(),
                      product_id: String(item.product_id),
                      quantity_sent: item.quantity_sent,
                      quantity_returned: item.quantity_returned,
                      quantity_scrap: item.quantity_scrap,
                      unit_cost: item.unit_cost,
                      notes: item.notes ?? '',
                  })),
    };
}

export function SubcontractOrderFormDialog({
    record,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    record: SubcontractOrder | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<OrderFormState>(() =>
        initialState(record),
    );

    const set = <K extends keyof OrderFormState>(
        key: K,
        value: OrderFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const setItem = <K extends keyof ItemState>(
        index: number,
        key: K,
        value: ItemState[K],
    ) => {
        setForm((previous) => ({
            ...previous,
            items: previous.items.map((item, itemIndex) =>
                itemIndex === index ? { ...item, [key]: value } : item,
            ),
        }));
    };

    const addItem = () => {
        setForm((previous) => ({
            ...previous,
            items: [...previous.items, emptyItem()],
        }));
    };

    const removeItem = (index: number) => {
        setForm((previous) => ({
            ...previous,
            items: previous.items.filter((_, itemIndex) => itemIndex !== index),
        }));
    };

    const itemsComplete = form.items.every(
        (item) => item.product_id !== '' && item.quantity_sent.trim() !== '',
    );

    const canSubmit =
        form.supplier_id !== '' &&
        form.items.length > 0 &&
        itemsComplete &&
        (record !== null || form.branch_id !== '');

    const buildPayload = (): Record<string, unknown> => ({
        supplier_id: Number(form.supplier_id),
        ...(record === null
            ? {
                  branch_id:
                      form.branch_id === '' ? null : Number(form.branch_id),
              }
            : {}),
        bill_of_material_id:
            form.bill_of_material_id === ''
                ? null
                : Number(form.bill_of_material_id),
        production_order_id:
            form.production_order_id === ''
                ? null
                : Number(form.production_order_id),
        due_date: form.due_date === '' ? null : form.due_date,
        notes: form.notes.trim() === '' ? null : form.notes,
        items: form.items.map((item) => ({
            product_id: Number(item.product_id),
            quantity_sent: item.quantity_sent.trim(),
            quantity_returned: item.quantity_returned.trim() || '0',
            quantity_scrap: item.quantity_scrap.trim() || '0',
            unit_cost: item.unit_cost.trim() || '0',
            notes: item.notes.trim() === '' ? null : item.notes,
        })),
    });

    return (
        <ManufacturingFormDialog
            title={
                record === null
                    ? t('page.subcontract_orders.add')
                    : t('page.subcontract_orders.edit')
            }
            description={t('page.subcontract_orders.form_description')}
            isSaving={isSaving}
            canSubmit={canSubmit}
            onClose={onClose}
            onSubmit={() => onSubmit(buildPayload())}
            size="xl"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <ManufacturingField
                    label={t('page.subcontract_orders.supplier')}
                    htmlFor="subcontract-supplier"
                >
                    <AsyncSelect<NamedOption>
                        value={form.supplier_id}
                        onValueChange={(value) => set('supplier_id', value)}
                        url="/api/suppliers"
                        label={t('page.subcontract_orders.supplier')}
                        labelFn={(supplier) => supplier.name}
                        placeholder={t(
                            'page.subcontract_orders.select_supplier',
                        )}
                        initialLabel={record?.supplier.name}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.subcontract_orders.branch')}
                    htmlFor="subcontract-branch"
                >
                    <AsyncSelect<NamedOption>
                        value={form.branch_id}
                        onValueChange={(value) => set('branch_id', value)}
                        url="/api/branches"
                        label={t('page.subcontract_orders.branch')}
                        labelFn={(branch) => branch.name}
                        placeholder={t('page.subcontract_orders.select_branch')}
                        disabled={record !== null}
                        initialLabel={record?.branch?.name}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.subcontract_orders.bom')}
                    htmlFor="subcontract-bom"
                >
                    <AsyncSelect<BomOption>
                        value={form.bill_of_material_id}
                        onValueChange={(value) =>
                            set('bill_of_material_id', value)
                        }
                        url="/api/boms"
                        label={t('page.subcontract_orders.bom')}
                        labelFn={(bom) => `${bom.code} — ${bom.name}`}
                        placeholder={t('page.subcontract_orders.select_bom')}
                        leadingOption={{
                            value: '',
                            label: t('page.subcontract_orders.no_bom'),
                        }}
                        initialLabel={
                            record?.bill_of_material
                                ? `${record.bill_of_material.finished_product.code} — ${record.bill_of_material.finished_product.name}`
                                : undefined
                        }
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.subcontract_orders.production_order')}
                    htmlFor="subcontract-production-order"
                >
                    <AsyncSelect<ProductionOrderOption>
                        value={form.production_order_id}
                        onValueChange={(value) =>
                            set('production_order_id', value)
                        }
                        url="/api/production-orders"
                        label={t('page.subcontract_orders.production_order')}
                        labelFn={(order) => order.order_number}
                        placeholder={t(
                            'page.subcontract_orders.select_production_order',
                        )}
                        leadingOption={{
                            value: '',
                            label: t(
                                'page.subcontract_orders.no_production_order',
                            ),
                        }}
                        initialLabel={record?.production_order?.order_number}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.subcontract_orders.due_date')}
                >
                    <FilterDatePicker
                        value={form.due_date}
                        onChange={(event) =>
                            set('due_date', event.target.value)
                        }
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.subcontract_orders.notes')}
                    htmlFor="subcontract-notes"
                    className="sm:col-span-2"
                >
                    <Textarea
                        id="subcontract-notes"
                        value={form.notes}
                        onChange={(event) => set('notes', event.target.value)}
                        rows={2}
                        maxLength={2000}
                    />
                </ManufacturingField>
            </div>

            <ManufacturingSection
                title={t('page.subcontract_orders.items')}
                description={t('page.subcontract_orders.items_hint')}
                actions={
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={addItem}
                    >
                        <Plus className="size-3.5" />
                        {t('page.subcontract_orders.add_item')}
                    </Button>
                }
            >
                <div className="space-y-2">
                    {form.items.map((item, index) => (
                        <div
                            key={item.key}
                            className="grid gap-2 rounded-md border p-3 sm:grid-cols-12"
                        >
                            <div className="sm:col-span-4">
                                <AsyncSelect<CodedOption>
                                    value={item.product_id}
                                    onValueChange={(value) =>
                                        setItem(index, 'product_id', value)
                                    }
                                    url="/api/products"
                                    label={t(
                                        'page.subcontract_orders.select_product',
                                    )}
                                    labelFn={(product) =>
                                        `${product.code} — ${product.name}`
                                    }
                                    placeholder={t(
                                        'page.subcontract_orders.select_product',
                                    )}
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <Input
                                    aria-label={t(
                                        'page.subcontract_orders.quantity_sent',
                                    )}
                                    inputMode="decimal"
                                    placeholder={t(
                                        'page.subcontract_orders.quantity_sent',
                                    )}
                                    value={item.quantity_sent}
                                    onChange={(event) =>
                                        setItem(
                                            index,
                                            'quantity_sent',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="sm:col-span-2">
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
                            <div className="sm:col-span-3">
                                <Input
                                    aria-label={t(
                                        'page.subcontract_orders.item_notes',
                                    )}
                                    placeholder={t(
                                        'page.subcontract_orders.item_notes',
                                    )}
                                    value={item.notes}
                                    onChange={(event) =>
                                        setItem(
                                            index,
                                            'notes',
                                            event.target.value,
                                        )
                                    }
                                    maxLength={255}
                                />
                            </div>
                            <div className="flex justify-end sm:col-span-1">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label={t(
                                        'page.subcontract_orders.remove_item',
                                    )}
                                    disabled={form.items.length === 1}
                                    onClick={() => removeItem(index)}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        </div>
                    ))}
                </div>
            </ManufacturingSection>
        </ManufacturingFormDialog>
    );
}

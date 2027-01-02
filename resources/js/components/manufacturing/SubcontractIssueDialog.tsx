'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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

type ComponentState = {
    key: string;
    product_id: string;
    warehouse_id: string;
    quantity: string;
    unit_cost: string;
    notes: string;
};

let componentKeySequence = 0;

function nextComponentKey(): string {
    componentKeySequence += 1;

    return `subcontract-component-${componentKeySequence}`;
}

function todayIso(): string {
    const now = new Date();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');

    return `${now.getFullYear()}-${month}-${day}`;
}

function initialState(order: SubcontractOrder): {
    issued_at: string;
    components: ComponentState[];
} {
    const components =
        order.items.length === 0
            ? [
                  {
                      key: nextComponentKey(),
                      product_id: '',
                      warehouse_id: '',
                      quantity: '',
                      unit_cost: '0',
                      notes: '',
                  },
              ]
            : order.items.map((item) => ({
                  key: nextComponentKey(),
                  product_id: String(item.product_id),
                  warehouse_id: '',
                  quantity: item.quantity_remaining,
                  unit_cost: item.unit_cost,
                  notes: '',
              }));

    return { issued_at: todayIso(), components };
}

export function SubcontractIssueDialog({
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
    const initial = initialState(order);
    const [issuedAt, setIssuedAt] = useState(initial.issued_at);
    const [components, setComponents] = useState<ComponentState[]>(
        initial.components,
    );

    const warehouseUrl =
        order.branch_id === null
            ? '/api/warehouses'
            : `/api/warehouses?branch_id=${order.branch_id}`;

    const setComponent = <K extends keyof ComponentState>(
        index: number,
        key: K,
        value: ComponentState[K],
    ) => {
        setComponents((previous) =>
            previous.map((component, componentIndex) =>
                componentIndex === index
                    ? { ...component, [key]: value }
                    : component,
            ),
        );
    };

    const addComponent = () => {
        setComponents((previous) => [
            ...previous,
            {
                key: nextComponentKey(),
                product_id: '',
                warehouse_id: '',
                quantity: '',
                unit_cost: '0',
                notes: '',
            },
        ]);
    };

    const removeComponent = (index: number) => {
        setComponents((previous) =>
            previous.filter((_, componentIndex) => componentIndex !== index),
        );
    };

    const complete = components.every(
        (component) =>
            component.product_id !== '' &&
            component.warehouse_id !== '' &&
            component.quantity.trim() !== '',
    );

    const canSubmit = components.length > 0 && complete;

    const buildPayload = (): Record<string, unknown> => ({
        issued_at: issuedAt === '' ? undefined : issuedAt,
        components: components.map((component) => ({
            product_id: Number(component.product_id),
            warehouse_id: Number(component.warehouse_id),
            quantity: component.quantity.trim(),
            unit_cost: component.unit_cost.trim() || '0',
            notes: component.notes.trim() === '' ? null : component.notes,
        })),
    });

    return (
        <ManufacturingFormDialog
            title={t('page.subcontract_orders.issue_title')}
            description={t('page.subcontract_orders.issue_description', {
                number: order.order_number,
            })}
            isSaving={isSaving}
            canSubmit={canSubmit}
            onClose={onClose}
            onSubmit={() => onSubmit(buildPayload())}
            size="xl"
        >
            <ManufacturingField label={t('page.subcontract_orders.issued_at')}>
                <FilterDatePicker
                    value={issuedAt}
                    onChange={(event) => setIssuedAt(event.target.value)}
                />
            </ManufacturingField>

            <ManufacturingSection
                title={t('page.subcontract_orders.issue_components')}
                description={t('page.subcontract_orders.issue_components_hint')}
                actions={
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={addComponent}
                    >
                        <Plus className="size-3.5" />
                        {t('page.subcontract_orders.add_component')}
                    </Button>
                }
            >
                <div className="space-y-2">
                    {components.map((component, index) => (
                        <div
                            key={component.key}
                            className="grid gap-2 rounded-md border p-3 sm:grid-cols-12"
                        >
                            <div className="sm:col-span-4">
                                <AsyncSelect<CodedOption>
                                    value={component.product_id}
                                    onValueChange={(value) =>
                                        setComponent(index, 'product_id', value)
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
                            <div className="sm:col-span-4">
                                <AsyncSelect<NamedOption>
                                    value={component.warehouse_id}
                                    onValueChange={(value) =>
                                        setComponent(
                                            index,
                                            'warehouse_id',
                                            value,
                                        )
                                    }
                                    url={warehouseUrl}
                                    label={t(
                                        'page.subcontract_orders.select_warehouse',
                                    )}
                                    labelFn={(warehouse) => warehouse.name}
                                    placeholder={t(
                                        'page.subcontract_orders.select_warehouse',
                                    )}
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <Input
                                    aria-label={t(
                                        'page.subcontract_orders.quantity',
                                    )}
                                    inputMode="decimal"
                                    placeholder={t(
                                        'page.subcontract_orders.quantity',
                                    )}
                                    value={component.quantity}
                                    onChange={(event) =>
                                        setComponent(
                                            index,
                                            'quantity',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="sm:col-span-1">
                                <Input
                                    aria-label={t(
                                        'page.subcontract_orders.unit_cost',
                                    )}
                                    inputMode="decimal"
                                    placeholder={t(
                                        'page.subcontract_orders.unit_cost',
                                    )}
                                    value={component.unit_cost}
                                    onChange={(event) =>
                                        setComponent(
                                            index,
                                            'unit_cost',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="flex justify-end sm:col-span-1">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label={t(
                                        'page.subcontract_orders.remove_component',
                                    )}
                                    disabled={components.length === 1}
                                    onClick={() => removeComponent(index)}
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

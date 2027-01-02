'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
} from '@/components/finance/FinanceFormDialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { PurchaseRfq, PurchaseRfqPayload } from './types';

interface NamedOption {
    id: number;
    name: string;
}

interface PurchaseRequestOption {
    id: number;
    pr_number: string | null;
}

interface ItemRow {
    key: string;
    product_id: string;
    product_label: string;
    unit_id: string;
    unit_label: string;
    description: string;
    quantity: string;
    target_unit_price: string;
    notes: string;
}

interface SupplierRow {
    key: string;
    supplier_id: string;
    supplier_label: string;
    notes: string;
}

interface FormValues {
    title: string;
    number: string;
    branch_id: string;
    branch_label: string;
    purchase_request_id: string;
    purchase_request_label: string;
    currency_code: string;
    due_date: string;
    notes: string;
    items: ItemRow[];
    suppliers: SupplierRow[];
}

const CURRENCIES = ['IDR', 'USD', 'EUR', 'SGD', 'MYR'];

function rowKey(): string {
    return Math.random().toString(36).slice(2);
}

function emptyItem(): ItemRow {
    return {
        key: rowKey(),
        product_id: '',
        product_label: '',
        unit_id: '',
        unit_label: '',
        description: '',
        quantity: '1',
        target_unit_price: '',
        notes: '',
    };
}

function emptySupplier(): SupplierRow {
    return {
        key: rowKey(),
        supplier_id: '',
        supplier_label: '',
        notes: '',
    };
}

function initialValues(rfq?: PurchaseRfq | null): FormValues {
    if (!rfq) {
        return {
            title: '',
            number: '',
            branch_id: '',
            branch_label: '',
            purchase_request_id: '',
            purchase_request_label: '',
            currency_code: 'IDR',
            due_date: toDateInputValue(
                new Date(Date.now() + 7 * 24 * 60 * 60 * 1000),
            ),
            notes: '',
            items: [emptyItem()],
            suppliers: [emptySupplier()],
        };
    }

    return {
        title: rfq.title,
        number: rfq.number,
        branch_id: rfq.branch_id ? String(rfq.branch_id) : '',
        branch_label: rfq.branch?.name ?? '',
        purchase_request_id: rfq.purchase_request_id
            ? String(rfq.purchase_request_id)
            : '',
        purchase_request_label: rfq.purchase_request?.pr_number ?? '',
        currency_code: rfq.currency_code || 'IDR',
        due_date: toDateInputValue(rfq.due_date),
        notes: rfq.notes ?? '',
        items: (rfq.items ?? []).map((item) => ({
            key: rowKey(),
            product_id: item.product_id ? String(item.product_id) : '',
            product_label: item.product?.name ?? '',
            unit_id: item.unit_id ? String(item.unit_id) : '',
            unit_label: item.unit?.name ?? '',
            description: item.description ?? '',
            quantity: item.quantity ?? '1',
            target_unit_price: item.target_unit_price ?? '',
            notes: item.notes ?? '',
        })),
        suppliers: (rfq.suppliers ?? []).map((supplier) => ({
            key: rowKey(),
            supplier_id: String(supplier.supplier_id),
            supplier_label: supplier.supplier?.name ?? '',
            notes: supplier.notes ?? '',
        })),
    };
}

export function PurchaseRfqFormDialog({
    rfq,
    onClose,
    onSubmit,
}: Readonly<{
    rfq?: PurchaseRfq | null;
    onClose: () => void;
    onSubmit: (payload: PurchaseRfqPayload) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const [values, setValues] = useState<FormValues>(() => initialValues(rfq));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const change = (changes: Partial<FormValues>) => {
        setValues((previous) => ({ ...previous, ...changes }));
        setErrors({});
        setFormError(null);
    };

    const updateItem = (index: number, changes: Partial<ItemRow>) => {
        setValues((previous) => ({
            ...previous,
            items: previous.items.map((item, itemIndex) =>
                itemIndex === index ? { ...item, ...changes } : item,
            ),
        }));
    };

    const updateSupplier = (index: number, changes: Partial<SupplierRow>) => {
        setValues((previous) => ({
            ...previous,
            suppliers: previous.suppliers.map((supplier, supplierIndex) =>
                supplierIndex === index
                    ? { ...supplier, ...changes }
                    : supplier,
            ),
        }));
    };

    const submit = async () => {
        const nextErrors: Record<string, string> = {};

        if (values.title.trim() === '') {
            nextErrors.title = t('purchase_rfq.ui.form.required');
        }

        if (values.due_date.trim() === '') {
            nextErrors.due_date = t('purchase_rfq.ui.form.required');
        }

        const invalidItem = values.items.some(
            (item) =>
                !(Number(item.quantity) > 0) ||
                (item.description.trim() === '' && item.product_id === ''),
        );

        if (invalidItem) {
            nextErrors.items = t('purchase_rfq.ui.form.item_required');
        }

        const invalidSupplier = values.suppliers.some(
            (supplier) => supplier.supplier_id === '',
        );

        if (invalidSupplier) {
            nextErrors.suppliers = t('purchase_rfq.ui.form.required');
        }

        if (Object.keys(nextErrors).length > 0) {
            setErrors(nextErrors);

            return;
        }

        setSaving(true);
        setFormError(null);

        const payload: PurchaseRfqPayload = {
            title: values.title.trim(),
            branch_id: values.branch_id ? Number(values.branch_id) : null,
            purchase_request_id: values.purchase_request_id
                ? Number(values.purchase_request_id)
                : null,
            currency_code: values.currency_code,
            due_date: values.due_date,
            notes: values.notes.trim() || null,
            items: values.items.map((item) => ({
                product_id: item.product_id ? Number(item.product_id) : null,
                unit_id: item.unit_id ? Number(item.unit_id) : null,
                description: item.description.trim() || null,
                quantity: Number(item.quantity),
                target_unit_price:
                    item.target_unit_price.trim() === ''
                        ? null
                        : Number(item.target_unit_price),
                notes: item.notes.trim() || null,
            })),
            suppliers: values.suppliers.map((supplier) => ({
                supplier_id: Number(supplier.supplier_id),
                notes: supplier.notes.trim() || null,
            })),
        };

        if (values.number.trim() !== '') {
            payload.number = values.number.trim();
        } else if (!rfq) {
            payload.number = null;
        }

        try {
            await onSubmit(payload);
            onClose();
        } catch (error) {
            const fieldErrors = mapFirstValidationErrors(error);
            setErrors(fieldErrors);
            setFormError(parseApiError(error).message);
        } finally {
            setSaving(false);
        }
    };

    return (
        <FinanceFormDialog
            title={
                rfq
                    ? t('purchase_rfq.ui.form.edit_title')
                    : t('purchase_rfq.ui.form.create_title')
            }
            description={t('purchase_rfq.ui.form.description')}
            isSaving={saving}
            submitLabel={
                saving
                    ? t('purchase_rfq.ui.action.saving')
                    : t('purchase_rfq.ui.action.save')
            }
            onClose={onClose}
            onSubmit={() => void submit()}
            size="xl"
        >
            <FinanceFormError message={formError} />

            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('purchase_rfq.ui.form.title')}
                    htmlFor="rfq-title"
                    error={errors.title}
                >
                    <Input
                        id="rfq-title"
                        value={values.title}
                        onChange={(event) =>
                            change({ title: event.target.value })
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.form.number')}
                    htmlFor="rfq-number"
                    error={errors.number}
                >
                    <Input
                        id="rfq-number"
                        value={values.number}
                        placeholder={t(
                            'purchase_rfq.ui.form.number_placeholder',
                        )}
                        onChange={(event) =>
                            change({ number: event.target.value })
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.form.branch')}
                    error={errors.branch_id}
                >
                    <AsyncSelect<NamedOption>
                        url="/api/branches"
                        value={values.branch_id}
                        initialLabel={values.branch_label}
                        label={t('purchase_rfq.ui.form.branch')}
                        placeholder={t('purchase_rfq.ui.form.select_branch')}
                        labelFn={(item) => item.name}
                        onValueChange={(value) =>
                            change({ branch_id: value, branch_label: '' })
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.form.purchase_request')}
                    error={errors.purchase_request_id}
                >
                    <AsyncSelect<PurchaseRequestOption>
                        url="/api/purchase-requests"
                        value={values.purchase_request_id}
                        initialLabel={values.purchase_request_label}
                        label={t('purchase_rfq.ui.form.purchase_request')}
                        placeholder={t(
                            'purchase_rfq.ui.form.select_purchase_request',
                        )}
                        labelFn={(item) => item.pr_number ?? `#${item.id}`}
                        onValueChange={(value) =>
                            change({
                                purchase_request_id: value,
                                purchase_request_label: '',
                            })
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.form.currency')}
                    htmlFor="rfq-currency"
                >
                    <Select
                        value={values.currency_code}
                        onValueChange={(value) =>
                            change({ currency_code: value })
                        }
                    >
                        <SelectTrigger id="rfq-currency" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {CURRENCIES.map((currency) => (
                                <SelectItem key={currency} value={currency}>
                                    {currency}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.form.due_date')}
                    htmlFor="rfq-due-date"
                    error={errors.due_date}
                >
                    <Input
                        id="rfq-due-date"
                        type="date"
                        value={values.due_date}
                        onChange={(event) =>
                            change({ due_date: event.target.value })
                        }
                    />
                </FinanceField>
            </div>

            <FinanceField
                label={t('purchase_rfq.ui.form.notes')}
                htmlFor="rfq-notes"
                error={errors.notes}
            >
                <Textarea
                    id="rfq-notes"
                    value={values.notes}
                    onChange={(event) => change({ notes: event.target.value })}
                />
            </FinanceField>

            <section className="space-y-3">
                <div className="flex items-center justify-between gap-2">
                    <h3 className="text-sm font-semibold">
                        {t('purchase_rfq.ui.form.items')}
                    </h3>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        onClick={() =>
                            change({ items: [...values.items, emptyItem()] })
                        }
                    >
                        <Plus className="size-3.5" />
                        {t('purchase_rfq.ui.form.add_item')}
                    </Button>
                </div>
                {errors.items ? (
                    <p
                        role="alert"
                        className="text-xs text-destructive-foreground"
                    >
                        {errors.items}
                    </p>
                ) : null}
                {values.items.length === 0 ? (
                    <p className="text-xs text-muted-foreground">
                        {t('purchase_rfq.ui.form.no_items')}
                    </p>
                ) : null}
                {values.items.map((item, index) => (
                    <div
                        key={item.key}
                        className="grid gap-3 rounded-xl bg-secondary/50 p-3 md:grid-cols-12"
                    >
                        <div className="md:col-span-3">
                            <FinanceField
                                label={t('purchase_rfq.ui.form.product')}
                            >
                                <AsyncSelect<NamedOption>
                                    url="/api/products"
                                    value={item.product_id}
                                    initialLabel={item.product_label}
                                    label={t('purchase_rfq.ui.form.product')}
                                    placeholder={t(
                                        'purchase_rfq.ui.form.select_product',
                                    )}
                                    labelFn={(option) => option.name}
                                    onValueChange={(value) =>
                                        updateItem(index, {
                                            product_id: value,
                                            product_label: '',
                                        })
                                    }
                                />
                            </FinanceField>
                        </div>
                        <div className="md:col-span-2">
                            <FinanceField
                                label={t('purchase_rfq.ui.form.unit')}
                            >
                                <AsyncSelect<NamedOption>
                                    url="/api/units"
                                    value={item.unit_id}
                                    initialLabel={item.unit_label}
                                    label={t('purchase_rfq.ui.form.unit')}
                                    placeholder={t(
                                        'purchase_rfq.ui.form.select_unit',
                                    )}
                                    labelFn={(option) => option.name}
                                    onValueChange={(value) =>
                                        updateItem(index, {
                                            unit_id: value,
                                            unit_label: '',
                                        })
                                    }
                                />
                            </FinanceField>
                        </div>
                        <div className="md:col-span-3">
                            <FinanceField
                                label={t(
                                    'purchase_rfq.ui.form.item_description',
                                )}
                            >
                                <Input
                                    value={item.description}
                                    onChange={(event) =>
                                        updateItem(index, {
                                            description: event.target.value,
                                        })
                                    }
                                />
                            </FinanceField>
                        </div>
                        <div className="md:col-span-1">
                            <FinanceField
                                label={t('purchase_rfq.ui.form.quantity')}
                            >
                                <Input
                                    type="number"
                                    min="0"
                                    step="0.0001"
                                    value={item.quantity}
                                    onChange={(event) =>
                                        updateItem(index, {
                                            quantity: event.target.value,
                                        })
                                    }
                                />
                            </FinanceField>
                        </div>
                        <div className="md:col-span-2">
                            <FinanceField
                                label={t(
                                    'purchase_rfq.ui.form.target_unit_price',
                                )}
                            >
                                <Input
                                    type="number"
                                    min="0"
                                    step="0.0001"
                                    value={item.target_unit_price}
                                    onChange={(event) =>
                                        updateItem(index, {
                                            target_unit_price:
                                                event.target.value,
                                        })
                                    }
                                />
                            </FinanceField>
                        </div>
                        <div className="flex items-end md:col-span-1">
                            <Button
                                type="button"
                                variant="destructive-soft"
                                size="icon"
                                aria-label={t(
                                    'purchase_rfq.ui.form.remove_item',
                                )}
                                onClick={() =>
                                    change({
                                        items: values.items.filter(
                                            (_, itemIndex) =>
                                                itemIndex !== index,
                                        ),
                                    })
                                }
                            >
                                <Trash2 className="size-3.5" />
                            </Button>
                        </div>
                        <div className="md:col-span-12">
                            <FinanceField
                                label={t('purchase_rfq.ui.form.item_notes')}
                            >
                                <Input
                                    value={item.notes}
                                    onChange={(event) =>
                                        updateItem(index, {
                                            notes: event.target.value,
                                        })
                                    }
                                />
                            </FinanceField>
                        </div>
                    </div>
                ))}
            </section>

            <section className="space-y-3">
                <div className="flex items-center justify-between gap-2">
                    <h3 className="text-sm font-semibold">
                        {t('purchase_rfq.ui.form.suppliers')}
                    </h3>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        onClick={() =>
                            change({
                                suppliers: [
                                    ...values.suppliers,
                                    emptySupplier(),
                                ],
                            })
                        }
                    >
                        <Plus className="size-3.5" />
                        {t('purchase_rfq.ui.form.add_supplier')}
                    </Button>
                </div>
                {errors.suppliers ? (
                    <p
                        role="alert"
                        className="text-xs text-destructive-foreground"
                    >
                        {errors.suppliers}
                    </p>
                ) : null}
                {values.suppliers.length === 0 ? (
                    <p className="text-xs text-muted-foreground">
                        {t('purchase_rfq.ui.form.no_suppliers')}
                    </p>
                ) : null}
                {values.suppliers.map((supplier, index) => (
                    <div
                        key={supplier.key}
                        className="grid gap-3 rounded-xl bg-secondary/50 p-3 md:grid-cols-12"
                    >
                        <div className="md:col-span-5">
                            <FinanceField
                                label={t('purchase_rfq.ui.form.supplier')}
                            >
                                <AsyncSelect<NamedOption>
                                    url="/api/suppliers"
                                    value={supplier.supplier_id}
                                    initialLabel={supplier.supplier_label}
                                    label={t('purchase_rfq.ui.form.supplier')}
                                    placeholder={t(
                                        'purchase_rfq.ui.form.select_supplier',
                                    )}
                                    labelFn={(option) => option.name}
                                    onValueChange={(value) =>
                                        updateSupplier(index, {
                                            supplier_id: value,
                                            supplier_label: '',
                                        })
                                    }
                                />
                            </FinanceField>
                        </div>
                        <div className="md:col-span-6">
                            <FinanceField
                                label={t('purchase_rfq.ui.form.supplier_notes')}
                            >
                                <Input
                                    value={supplier.notes}
                                    onChange={(event) =>
                                        updateSupplier(index, {
                                            notes: event.target.value,
                                        })
                                    }
                                />
                            </FinanceField>
                        </div>
                        <div className="flex items-end md:col-span-1">
                            <Button
                                type="button"
                                variant="destructive-soft"
                                size="icon"
                                aria-label={t(
                                    'purchase_rfq.ui.form.remove_supplier',
                                )}
                                onClick={() =>
                                    change({
                                        suppliers: values.suppliers.filter(
                                            (_, supplierIndex) =>
                                                supplierIndex !== index,
                                        ),
                                    })
                                }
                            >
                                <Trash2 className="size-3.5" />
                            </Button>
                        </div>
                    </div>
                ))}
            </section>
        </FinanceFormDialog>
    );
}

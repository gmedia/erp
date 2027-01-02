'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
} from '@/components/finance/FinanceFormDialog';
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
import { parseApiError } from '@/utils/errorHandling';
import { useState } from 'react';
import type {
    PurchaseRfq,
    PurchaseRfqAwardPayload,
    PurchaseRfqComparison,
} from './types';

interface WarehouseOption {
    id: number;
    name: string;
}

export function PurchaseRfqAwardDialog({
    rfq,
    comparison,
    onClose,
    onSubmit,
}: Readonly<{
    rfq: PurchaseRfq;
    comparison: PurchaseRfqComparison | undefined;
    onClose: () => void;
    onSubmit: (payload: PurchaseRfqAwardPayload) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const suppliers = rfq.suppliers ?? [];
    const defaultSupplierId =
        comparison?.recommended_supplier_id ??
        rfq.awarded_supplier_id ??
        suppliers[0]?.supplier_id ??
        null;
    const [supplierId, setSupplierId] = useState(
        defaultSupplierId !== null ? String(defaultSupplierId) : '',
    );
    const [warehouseId, setWarehouseId] = useState('');
    const [orderDate, setOrderDate] = useState(toDateInputValue(new Date()));
    const [expectedDeliveryDate, setExpectedDeliveryDate] = useState('');
    const [paymentTerms, setPaymentTerms] = useState('');
    const [notes, setNotes] = useState('');
    const [shippingAddress, setShippingAddress] = useState('');
    const [formError, setFormError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const submit = async () => {
        if (supplierId === '' || warehouseId === '') {
            setFormError(t('purchase_rfq.ui.award.required'));

            return;
        }

        setSaving(true);
        setFormError(null);

        try {
            await onSubmit({
                supplier_id: Number(supplierId),
                warehouse_id: Number(warehouseId),
                order_date: orderDate || null,
                expected_delivery_date: expectedDeliveryDate || null,
                payment_terms: paymentTerms.trim() || null,
                notes: notes.trim() || null,
                shipping_address: shippingAddress.trim() || null,
            });
            onClose();
        } catch (error) {
            setFormError(parseApiError(error).message);
        } finally {
            setSaving(false);
        }
    };

    return (
        <FinanceFormDialog
            title={t('purchase_rfq.ui.award.title')}
            description={t('purchase_rfq.ui.award.description')}
            isSaving={saving}
            submitLabel={
                saving
                    ? t('purchase_rfq.ui.award.confirming')
                    : t('purchase_rfq.ui.award.confirm')
            }
            onClose={onClose}
            onSubmit={() => void submit()}
            size="lg"
        >
            <FinanceFormError message={formError} />
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('purchase_rfq.ui.award.supplier')}
                    htmlFor="rfq-award-supplier"
                >
                    <Select
                        value={supplierId}
                        onValueChange={(value) => {
                            setSupplierId(value);
                            setFormError(null);
                        }}
                    >
                        <SelectTrigger
                            id="rfq-award-supplier"
                            className="w-full"
                        >
                            <SelectValue
                                placeholder={t(
                                    'purchase_rfq.ui.award.select_supplier',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            {suppliers.map((supplier) => {
                                const recommended =
                                    supplier.supplier_id ===
                                    comparison?.recommended_supplier_id;

                                return (
                                    <SelectItem
                                        key={supplier.id}
                                        value={String(supplier.supplier_id)}
                                    >
                                        {supplier.supplier?.name ??
                                            `#${supplier.supplier_id}`}
                                        {recommended
                                            ? ` (${t('purchase_rfq.ui.comparison.recommended')})`
                                            : ''}
                                    </SelectItem>
                                );
                            })}
                        </SelectContent>
                    </Select>
                </FinanceField>
                <FinanceField label={t('purchase_rfq.ui.award.warehouse')}>
                    <AsyncSelect<WarehouseOption>
                        url="/api/warehouses"
                        label={t('purchase_rfq.ui.award.warehouse')}
                        value={warehouseId}
                        placeholder={t(
                            'purchase_rfq.ui.award.select_warehouse',
                        )}
                        labelFn={(item) => item.name}
                        onValueChange={(value) => {
                            setWarehouseId(value);
                            setFormError(null);
                        }}
                    />
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.award.order_date')}
                    htmlFor="rfq-award-order-date"
                >
                    <Input
                        id="rfq-award-order-date"
                        type="date"
                        value={orderDate}
                        onChange={(event) => setOrderDate(event.target.value)}
                    />
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.award.expected_delivery_date')}
                    htmlFor="rfq-award-expected-date"
                >
                    <Input
                        id="rfq-award-expected-date"
                        type="date"
                        value={expectedDeliveryDate}
                        onChange={(event) =>
                            setExpectedDeliveryDate(event.target.value)
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.award.payment_terms')}
                    htmlFor="rfq-award-payment-terms"
                >
                    <Input
                        id="rfq-award-payment-terms"
                        value={paymentTerms}
                        onChange={(event) =>
                            setPaymentTerms(event.target.value)
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('purchase_rfq.ui.award.shipping_address')}
                    htmlFor="rfq-award-shipping"
                >
                    <Input
                        id="rfq-award-shipping"
                        value={shippingAddress}
                        onChange={(event) =>
                            setShippingAddress(event.target.value)
                        }
                    />
                </FinanceField>
            </div>
            <FinanceField
                label={t('purchase_rfq.ui.award.notes')}
                htmlFor="rfq-award-notes"
            >
                <Textarea
                    id="rfq-award-notes"
                    value={notes}
                    onChange={(event) => setNotes(event.target.value)}
                />
            </FinanceField>
        </FinanceFormDialog>
    );
}

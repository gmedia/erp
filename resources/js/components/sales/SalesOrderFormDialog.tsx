'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { memo, useEffect, useMemo, useState } from 'react';
import { type Resolver, useFieldArray, useForm } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { EntityFormItemSectionHeader } from '@/components/common/EntityFormItemTable';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { TransactionLineItemsTable } from '@/components/common/TransactionLineItemsTable';
import { SalesOrderMilestoneSection } from '@/components/sales/SalesOrderMilestoneSection';
import { SalesQuotationItemFormDialog } from '@/components/sales/SalesQuotationItemFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityFormItemDialog } from '@/hooks/useEntityFormItemDialog';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import { type SalesOrder, type SalesOrderFormData } from '@/types/sales-order';
import { type SalesQuotationItemFormData } from '@/types/sales-quotation';
import { toDateInputValue } from '@/utils/date-format';
import { salesOrderFormSchema } from '@/utils/schemas';

interface SalesOrderFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    salesOrder?: SalesOrder | null;
    item?: SalesOrder | null;
    entity?: SalesOrder | null;
    onSubmit: (data: SalesOrderFormData) => void;
    isLoading?: boolean;
}

type CustomerCategoryCarrier = {
    category?: { id?: number | null } | null;
    category_id?: number | null;
};

const customerCategoryIdOf = (
    order?: { customer?: CustomerCategoryCarrier | null } | null,
): string => {
    const id = order?.customer?.category?.id ?? order?.customer?.category_id;

    return id ? String(id) : '';
};

const getSalesOrderFormDefaults = (
    order?: SalesOrder | null,
): SalesOrderFormData => {
    if (!order) {
        return {
            customer_id: '',
            branch_id: '',
            department_id: '',
            order_date: toDateInputValue(new Date()),
            expected_delivery_date: '',
            billing_mode: 'standard',
            payment_terms: '',
            notes: '',
            items: [],
            milestones: [],
        };
    }

    return {
        customer_id: order.customer?.id ? String(order.customer.id) : '',
        branch_id: order.branch?.id ? String(order.branch.id) : '',
        department_id: order.department?.id ? String(order.department.id) : '',
        order_date: order.order_date
            ? toDateInputValue(order.order_date)
            : toDateInputValue(new Date()),
        expected_delivery_date: order.expected_delivery_date
            ? toDateInputValue(order.expected_delivery_date)
            : '',
        billing_mode: order.billing_mode,
        payment_terms: order.payment_terms || '',
        notes: order.notes || '',
        items: (order.items || []).map((it) => ({
            item_type: it.item_type,
            product_id: it.product_id ? String(it.product_id) : '',
            product_label: it.product?.name ?? '',
            unit_id: it.unit_id ? String(it.unit_id) : '',
            unit_label: '',
            description: it.description || '',
            quantity: Number(it.quantity || 0),
            unit_price: Number(it.unit_price || 0),
            price_source: it.price_source,
            is_tax_inclusive: Boolean(it.is_tax_inclusive),
            discount_percent: Number(it.discount_percent || 0),
            tax_group_id: it.tax_group_id ? String(it.tax_group_id) : '',
            tax_group_label: it.tax_group?.name ?? '',
            tax_percent: Number(it.tax_percent || 0),
        })),
        milestones: (order.billing_milestones || []).map((m) => ({
            name: m.name,
            percentage: Number(m.percentage),
            amount: Number(m.amount),
            due_condition: m.due_condition ?? '',
        })),
    };
};

export const SalesOrderFormDialog = memo<SalesOrderFormDialogProps>(
    function SalesOrderFormDialog({
        open,
        onOpenChange,
        salesOrder,
        item,
        entity,
        onSubmit,
        isLoading = false,
    }) {
        const { t } = useTranslation();
        const fl = (key: string, fallback: string) => {
            const translated = t(`form_fields.sales_orders.${key}`);

            return translated === `form_fields.sales_orders.${key}`
                ? fallback
                : translated;
        };

        const active = salesOrder || item || entity;
        const defaultValues = useMemo(
            () => getSalesOrderFormDefaults(active),
            [active],
        );

        const form = useForm<SalesOrderFormData>({
            resolver: zodResolver(salesOrderFormSchema) as Resolver<
                SalesOrderFormData,
                unknown,
                SalesOrderFormData
            >,
            defaultValues,
        });

        const { fields, append, remove, update } = useFieldArray({
            control: form.control,
            name: 'items',
        });

        const watchedItems = form.watch('items');
        const branchId = form.watch('branch_id');
        const orderDate = form.watch('order_date');
        const billingMode = form.watch('billing_mode');
        const [customerCategoryId, setCustomerCategoryId] = useState(
            customerCategoryIdOf(active),
        );

        useEffect(() => {
            setCustomerCategoryId(customerCategoryIdOf(active));
        }, [active, open]);

        const {
            isItemDialogOpen,
            item: selectedItem,
            handleCreateNewItem,
            handleEditItem,
            handleItemDialogOpenChange,
            handleSaveItem,
        } = useEntityFormItemDialog<SalesQuotationItemFormData>({
            items: watchedItems,
            appendItem: append,
            updateItem: update,
        });

        useResetFormOnDefaultValues(form, defaultValues, { enabled: open });

        const handleFormSubmit = (data: SalesOrderFormData) => {
            onSubmit(data);
        };

        return (
            <>
                <EntityForm
                    form={form}
                    open={open}
                    onOpenChange={onOpenChange}
                    title={
                        active
                            ? fl('edit_title', 'Edit Sales Order')
                            : fl('add_title', 'Add Sales Order')
                    }
                    onSubmit={handleFormSubmit}
                    isLoading={isLoading}
                    className="sm:max-w-[1100px]"
                >
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <AsyncSelectField<CustomerCategoryCarrier>
                            name="customer_id"
                            label={fl('customer', 'Customer')}
                            placeholder={fl(
                                'customer_placeholder',
                                'Select Customer',
                            )}
                            url="/api/customers"
                            initialLabel={active?.customer?.name}
                            onItemSelect={(customer) => {
                                setCustomerCategoryId(
                                    customerCategoryIdOf({ customer }),
                                );
                            }}
                        />
                        <AsyncSelectField
                            name="branch_id"
                            label={fl('branch', 'Branch')}
                            placeholder={fl(
                                'branch_placeholder',
                                'Select Branch',
                            )}
                            url="/api/branches"
                            initialLabel={active?.branch?.name}
                        />
                        <DatePickerField
                            name="order_date"
                            label={fl('order_date', 'Order Date')}
                        />
                        <DatePickerField
                            name="expected_delivery_date"
                            label={fl(
                                'expected_delivery_date',
                                'Expected Delivery',
                            )}
                        />
                        <SelectField
                            name="billing_mode"
                            label={fl('billing_mode', 'Billing Mode')}
                            options={[
                                {
                                    value: 'standard',
                                    label: fl(
                                        'billing_mode_standard',
                                        'Standard',
                                    ),
                                },
                                {
                                    value: 'milestone',
                                    label: fl(
                                        'billing_mode_milestone',
                                        'Milestone',
                                    ),
                                },
                            ]}
                        />
                        <InputField
                            name="payment_terms"
                            label={fl('payment_terms', 'Payment Terms')}
                            placeholder={fl(
                                'payment_terms_placeholder',
                                'e.g., Net 30',
                            )}
                        />
                    </div>
                    <TextareaField
                        name="notes"
                        label={fl('notes', 'Notes')}
                        placeholder={fl(
                            'notes_placeholder',
                            'Additional notes...',
                        )}
                    />

                    <EntityFormItemSectionHeader
                        title={fl('items_title', 'Order Items')}
                        onAddItem={handleCreateNewItem}
                    />

                    <TransactionLineItemsTable
                        items={fields}
                        includeDiscount
                        onEdit={handleEditItem}
                        onRemove={remove}
                    />

                    {billingMode === 'milestone' ? (
                        <SalesOrderMilestoneSection control={form.control} />
                    ) : null}
                </EntityForm>

                <SalesQuotationItemFormDialog
                    open={isItemDialogOpen}
                    onOpenChange={handleItemDialogOpenChange}
                    item={selectedItem ?? null}
                    onSave={handleSaveItem}
                    branchId={branchId}
                    transactionDate={orderDate}
                    customerCategoryId={customerCategoryId}
                />
            </>
        );
    },
);

'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { memo, useEffect, useMemo } from 'react';
import { useFieldArray, useForm, type Resolver } from 'react-hook-form';

import { DraftPrefillBanner } from '@/components/assistant/DraftPrefillBanner';
import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import {
    customerCategoryIdOf,
    mapSalesDraftItemsToFormDefaults,
    mapSalesItemsToFormDefaults,
} from '@/components/sales/sales-document-helpers';
import {
    SalesDocumentCustomerBranchFields,
    SalesDocumentItemsSection,
    useCustomerCategoryState,
    useFallbackTranslator,
} from '@/components/sales/sales-document-shared';
import { SalesOrderMilestoneSection } from '@/components/sales/SalesOrderMilestoneSection';
import { SalesQuotationItemFormDialog } from '@/components/sales/SalesQuotationItemFormDialog';
import { useEntityFormItemDialog } from '@/hooks/useEntityFormItemDialog';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import {
    prefillId,
    prefillString,
    type DraftActionItem,
} from '@/lib/assistant-draft-prefill';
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
    draftPrefill?: DraftActionItem | null;
}

const getSalesOrderFormDefaults = (
    order?: SalesOrder | null,
    draftPrefill?: DraftActionItem | null,
): SalesOrderFormData => {
    if (!order) {
        const prefill = draftPrefill?.prefill ?? {};

        return {
            customer_id: prefillId(prefill.customer_id),
            branch_id: prefillId(prefill.branch_id),
            department_id: '',
            default_warehouse_id: '',
            order_date: toDateInputValue(new Date()),
            expected_delivery_date:
                prefillString(prefill.expected_delivery_date) ?? '',
            billing_mode: 'standard',
            payment_terms: '',
            notes: prefillString(prefill.notes) ?? '',
            items: mapSalesDraftItemsToFormDefaults(prefill.items),
            milestones: [],
        };
    }

    return {
        customer_id: order.customer?.id ? String(order.customer.id) : '',
        branch_id: order.branch?.id ? String(order.branch.id) : '',
        department_id: order.department?.id ? String(order.department.id) : '',
        default_warehouse_id: order.default_warehouse?.id
            ? String(order.default_warehouse.id)
            : '',
        order_date: order.order_date
            ? toDateInputValue(order.order_date)
            : toDateInputValue(new Date()),
        expected_delivery_date: order.expected_delivery_date
            ? toDateInputValue(order.expected_delivery_date)
            : '',
        billing_mode: order.billing_mode,
        payment_terms: order.payment_terms || '',
        notes: order.notes || '',
        items: mapSalesItemsToFormDefaults(order.items),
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
        draftPrefill = null,
    }) {
        const translate = useFallbackTranslator();
        const fl = (key: string, fallback: string) =>
            translate(`form_fields.sales_orders.${key}`, fallback);

        const active = salesOrder || item || entity;
        const isDraftPrefilled = draftPrefill !== null && !active;
        const defaultValues = useMemo(
            () => getSalesOrderFormDefaults(active, draftPrefill),
            [active, draftPrefill],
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
        const { customerCategoryId, setCustomerCategoryId } =
            useCustomerCategoryState(active, open);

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

        useEffect(() => {
            if (
                billingMode !== 'milestone' &&
                form.getValues('milestones').length > 0
            ) {
                form.setValue('milestones', [], { shouldValidate: false });
            }
        }, [billingMode, form]);

        const handleFormSubmit = (data: SalesOrderFormData) => {
            onSubmit({
                ...data,
                milestones:
                    data.billing_mode === 'milestone' ? data.milestones : [],
            });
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
                    {isDraftPrefilled && (
                        <DraftPrefillBanner warnings={draftPrefill?.warnings} />
                    )}
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <SalesDocumentCustomerBranchFields
                            customerLabel={fl('customer', 'Customer')}
                            customerPlaceholder={fl(
                                'customer_placeholder',
                                'Select Customer',
                            )}
                            customerInitialLabel={active?.customer?.name}
                            branchLabel={fl('branch', 'Branch')}
                            branchPlaceholder={fl(
                                'branch_placeholder',
                                'Select Branch',
                            )}
                            branchInitialLabel={active?.branch?.name}
                            onCustomerSelect={(customer) => {
                                setCustomerCategoryId(
                                    customerCategoryIdOf({ customer }),
                                );
                            }}
                        />
                        <AsyncSelectField
                            name="default_warehouse_id"
                            label={fl('default_warehouse', 'Default Warehouse')}
                            placeholder={fl(
                                'default_warehouse_placeholder',
                                'Select default warehouse',
                            )}
                            url="/api/warehouses"
                            initialLabel={active?.default_warehouse?.name}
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

                    <SalesDocumentItemsSection
                        title={fl('items_title', 'Order Items')}
                        items={fields}
                        onAddItem={handleCreateNewItem}
                        onEditItem={handleEditItem}
                        onRemoveItem={remove}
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
                    showOrderFields
                />
            </>
        );
    },
);
